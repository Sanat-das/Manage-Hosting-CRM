<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\PeriodCorrectionRequest;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Correction-request workflow for invoices frozen by a financial period.
 *
 * A user asks to correct an invoice whose period is locked or closed; an
 * authorized user approves (which re-opens the period through the audited
 * transitions) or rejects. The correction itself is never applied here: once
 * the period is open the edit goes through the normal guarded, versioned
 * invoice path.
 */
class PeriodCorrectionRequestService
{
    public function __construct(
        private readonly FinancialPeriodService $periods,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Open a pending correction request for a frozen invoice.
     *
     * @throws ValidationException when the reason is empty, the invoice's
     *                             period is not locked or closed, or a
     *                             pending request already exists
     */
    public function request(Invoice $invoice, string $reason, User $requester): PeriodCorrectionRequest
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required for a correction request.',
            ]);
        }

        $date = $invoice->invoice_date ?? $invoice->created_at;
        $period = $date !== null ? $this->periods->forDate($date) : null;

        if ($period === null || $period->isOpen()) {
            throw ValidationException::withMessages([
                'period' => 'This invoice is not in a locked or closed financial period.',
            ]);
        }

        $alreadyPending = PeriodCorrectionRequest::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', PeriodCorrectionRequest::STATUS_PENDING)
            ->exists();

        if ($alreadyPending) {
            throw ValidationException::withMessages([
                'invoice' => 'A correction request is already pending for this invoice.',
            ]);
        }

        $correction = PeriodCorrectionRequest::create([
            'invoice_id' => $invoice->id,
            'financial_period_id' => $period->id,
            'requested_by' => $requester->id,
            'reason' => $reason,
            'status' => PeriodCorrectionRequest::STATUS_PENDING,
        ]);

        $this->audit->activity(
            'period_correction.requested',
            null,
            [
                'invoice_id' => $invoice->id,
                'period' => $period->name,
                'reason' => $reason,
            ],
            "Correction requested for invoice {$invoice->invoice_no} in period {$period->name}.",
            $correction,
            $requester->id,
        );

        return $correction;
    }

    /**
     * Approve a pending request and bring its period back to OPEN.
     *
     * A closed period is first reopened to LOCKED (the controlled correction
     * step), then unlocked; a locked period is unlocked directly. Every
     * transition is written to the financial-period audit trail, and the
     * decision itself is audited as period_correction.approved.
     *
     * @throws ValidationException when the request is no longer pending
     * @throws AuthorizationException when the decider may not reopen periods
     */
    public function approve(PeriodCorrectionRequest $request, User $decider, ?string $decisionReason = null): PeriodCorrectionRequest
    {
        $this->assertPending($request, 'approved');

        if (! $decider->hasPermission('accounting.reopen_period')) {
            throw new AuthorizationException('Approving a period correction requires the accounting.reopen_period permission.');
        }

        return DB::transaction(function () use ($request, $decider, $decisionReason): PeriodCorrectionRequest {
            $request->update([
                'status' => PeriodCorrectionRequest::STATUS_APPROVED,
                'decided_by' => $decider->id,
                'decided_at' => now(),
                'decision_reason' => $decisionReason,
            ]);

            $period = $request->period;
            $reason = "Correction request #{$request->id} approved";

            if ($period->isClosed()) {
                $this->periods->reopen($period, $decider, $reason);
                $period = $period->fresh() ?? $period;
            }

            if ($period->isLocked()) {
                $this->periods->unlock($period, $decider, $reason);
            }

            $this->audit->activity(
                'period_correction.approved',
                null,
                [
                    'invoice_id' => $request->invoice_id,
                    'period' => $period->name,
                    'decision_reason' => $decisionReason,
                ],
                "Correction request #{$request->id} approved for invoice #{$request->invoice_id}.",
                $request,
                $decider->id,
            );

            return $request->fresh() ?? $request;
        });
    }

    /**
     * Reject a pending request. The period is left exactly as it was.
     *
     * @throws ValidationException when the request is no longer pending
     * @throws AuthorizationException when the decider may neither reopen nor adjust
     */
    public function reject(PeriodCorrectionRequest $request, User $decider, string $decisionReason): PeriodCorrectionRequest
    {
        $this->assertPending($request, 'rejected');

        if (! $decider->hasPermission('accounting.reopen_period') && ! $decider->hasPermission('accounting.adjust')) {
            throw new AuthorizationException('Rejecting a period correction requires the accounting.reopen_period or accounting.adjust permission.');
        }

        $request->update([
            'status' => PeriodCorrectionRequest::STATUS_REJECTED,
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_reason' => $decisionReason,
        ]);

        $this->audit->activity(
            'period_correction.rejected',
            null,
            [
                'invoice_id' => $request->invoice_id,
                'period' => $request->period?->name,
                'decision_reason' => $decisionReason,
            ],
            "Correction request #{$request->id} rejected.",
            $request,
            $decider->id,
        );

        return $request;
    }

    /**
     * Cancel a pending request: the requester, or an administrator.
     *
     * @throws ValidationException when the request is no longer pending
     * @throws AuthorizationException when the actor is neither the requester nor an admin
     */
    public function cancel(PeriodCorrectionRequest $request, User $actor): PeriodCorrectionRequest
    {
        $this->assertPending($request, 'cancelled');

        if ((int) $request->requested_by !== (int) $actor->id && ! $actor->isAdmin()) {
            throw new AuthorizationException('Only the requester or an administrator can cancel a correction request.');
        }

        $request->update([
            'status' => PeriodCorrectionRequest::STATUS_CANCELLED,
        ]);

        $this->audit->activity(
            'period_correction.cancelled',
            null,
            [
                'invoice_id' => $request->invoice_id,
                'period' => $request->period?->name,
            ],
            "Correction request #{$request->id} cancelled.",
            $request,
            $actor->id,
        );

        return $request;
    }

    /**
     * Only a pending request may move to a decided or cancelled status.
     *
     * @throws ValidationException
     */
    private function assertPending(PeriodCorrectionRequest $request, string $action): void
    {
        if (! $request->isPending()) {
            throw ValidationException::withMessages([
                'status' => "Only a pending correction request can be {$action}.",
            ]);
        }
    }
}
