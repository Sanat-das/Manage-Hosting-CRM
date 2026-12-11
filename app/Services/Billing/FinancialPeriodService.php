<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Accounting periods for billing.
 *
 * Resolves the period a date belongs to (creating the Indian financial year
 * row on demand), answers whether an invoice is currently frozen by its
 * period, and owns the open -> locked -> closed lifecycle together with the
 * audit trail each transition writes.
 */
class FinancialPeriodService
{
    /**
     * The period containing the date, or null when no period covers it.
     *
     * Overlapping rows (a quarter inside a year) resolve to the row that
     * starts last, i.e. the narrowest enclosing period.
     */
    public function forDate(CarbonInterface|string $date): ?FinancialPeriod
    {
        return FinancialPeriod::query()
            ->forDate($date)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The period containing the date, creating the Indian financial year
     * (Apr 1 – Mar 31) row when none exists yet.
     */
    public function ensureForDate(CarbonInterface|string $date): FinancialPeriod
    {
        $period = $this->forDate($date);

        if ($period !== null) {
            return $period;
        }

        $day = Carbon::parse($date);
        $startYear = $day->month >= 4 ? $day->year : $day->year - 1;
        $start = Carbon::create($startYear, 4, 1)->startOfDay();

        return FinancialPeriod::firstOrCreate(
            ['name' => $this->financialYearName($startYear)],
            [
                'start_date' => $start->toDateString(),
                'end_date' => $start->copy()->addYear()->subDay()->toDateString(),
                'status' => FinancialPeriod::STATUS_OPEN,
            ],
        );
    }

    /**
     * Whether the invoice's period is locked or closed. The document date
     * decides; an undated invoice falls back to when it was raised.
     */
    public function isLockedFor(Invoice $invoice): bool
    {
        $date = $invoice->invoice_date ?? $invoice->created_at;

        if ($date === null) {
            return false;
        }

        $period = $this->forDate($date);

        return $period !== null && ! $period->isOpen();
    }

    /**
     * Throw a 'period' validation error when the invoice sits in a locked or
     * closed period and the user may not reopen it.
     *
     * @throws ValidationException
     */
    public function assertPeriodEditable(Invoice $invoice, ?User $user = null): void
    {
        $date = $invoice->invoice_date ?? $invoice->created_at;

        if ($date === null) {
            return;
        }

        $period = $this->forDate($date);

        if ($period === null || $period->isOpen()) {
            return;
        }

        $user ??= auth()->user();

        if ($user?->hasPermission('accounting.reopen_period')) {
            return;
        }

        throw ValidationException::withMessages([
            'period' => $this->lockedMessage($period),
        ]);
    }

    /**
     * The validation message for an edit blocked by a period. Shared with the
     * invoice form request so the wording cannot drift.
     */
    public function lockedMessage(FinancialPeriod $period): string
    {
        return "The financial period {$period->name} is {$period->status}. Direct edits are blocked; an authorized adjustment is required.";
    }

    /**
     * Freeze an open period.
     *
     * @throws DomainException when the period is not open
     */
    public function lock(FinancialPeriod $period, ?User $actor = null, ?string $reason = null): FinancialPeriod
    {
        if (! $period->isOpen()) {
            throw new DomainException("Financial period {$period->name} cannot be locked from status {$period->status}.");
        }

        $actorId = $actor?->id ?? auth()->id();

        $period->update([
            'status' => FinancialPeriod::STATUS_LOCKED,
            'locked_at' => now(),
            'locked_by' => $actorId,
        ]);

        $this->record('financial_period.locked', $period, $actorId, $reason);

        return $period;
    }

    /**
     * Re-open a locked period for edits.
     *
     * @throws DomainException when the period is not locked
     */
    public function unlock(FinancialPeriod $period, ?User $actor = null, ?string $reason = null): FinancialPeriod
    {
        if (! $period->isLocked()) {
            throw new DomainException("Financial period {$period->name} cannot be unlocked from status {$period->status}.");
        }

        $period->update([
            'status' => FinancialPeriod::STATUS_OPEN,
            'locked_at' => null,
            'locked_by' => null,
        ]);

        $this->record('financial_period.unlocked', $period, $actor?->id ?? auth()->id(), $reason);

        return $period;
    }

    /**
     * Close a locked period once its filings are done.
     *
     * @throws DomainException when the period is not locked
     */
    public function close(FinancialPeriod $period, ?User $actor = null, ?string $reason = null): FinancialPeriod
    {
        if (! $period->isLocked()) {
            throw new DomainException("Financial period {$period->name} cannot be closed from status {$period->status}.");
        }

        $period->update([
            'status' => FinancialPeriod::STATUS_CLOSED,
            'closed_at' => now(),
        ]);

        $this->record('financial_period.closed', $period, $actor?->id ?? auth()->id(), $reason);

        return $period;
    }

    /**
     * Re-open a closed period for a correction.
     *
     * This is a controlled correction step, not a routine unlock: a closed
     * period has usually been filed, so it returns to LOCKED (edits still
     * need accounting.reopen_period) and must be closed again deliberately.
     *
     * @throws DomainException when the period is not closed
     */
    public function reopen(FinancialPeriod $period, ?User $actor = null, ?string $reason = null): FinancialPeriod
    {
        if (! $period->isClosed()) {
            throw new DomainException("Financial period {$period->name} cannot be reopened from status {$period->status}.");
        }

        $period->update([
            'status' => FinancialPeriod::STATUS_LOCKED,
            'closed_at' => null,
        ]);

        $this->record('financial_period.reopened', $period, $actor?->id ?? auth()->id(), $reason);

        return $period;
    }

    /**
     * Write the transition to the activity stream when the recorder exists.
     *
     * The reason is operator-supplied context for why the period moved, so it
     * is recorded only when one was given.
     */
    private function record(string $action, FinancialPeriod $period, ?int $actorId, ?string $reason = null): void
    {
        if (! class_exists(AuditRecorder::class)) {
            return;
        }

        $metadata = ['period' => $period->name, 'actor' => $actorId];

        if ($reason !== null && $reason !== '') {
            $metadata['reason'] = $reason;
        }

        app(AuditRecorder::class)->activity(
            $action,
            null,
            $metadata,
            "Financial period {$period->name}: {$action}.",
            $period,
            $actorId,
        );
    }

    /**
     * The display name of an Indian financial year, e.g. FY 2026-27.
     */
    private function financialYearName(int $startYear): string
    {
        return sprintf('FY %d-%02d', $startYear, ($startYear + 1) % 100);
    }
}
