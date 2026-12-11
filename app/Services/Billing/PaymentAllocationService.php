<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The allocation ledger of completed payments onto invoices.
 *
 * Every slice of a payment applied to an invoice is one PaymentAllocation
 * row. The ledger is append-only: reverse() keeps the row and marks it
 * reversed, so the history of what was applied stays intact.
 *
 * This service only maintains the ledger. It never changes invoice totals,
 * paid_amount or the customer wallet credit.
 */
class PaymentAllocationService
{
    /**
     * Apply part of a completed payment to an invoice.
     *
     * The amount is rounded to 2dp. It must be positive, the payment must be
     * completed, and the active allocations of the payment may never exceed
     * the payment's own amount.
     *
     * @throws InvalidArgumentException when the amount is not positive, the
     *                                  payment is not completed, or the
     *                                  payment would be over-allocated.
     */
    public function allocate(Payment $payment, Invoice $invoice, float $amount, ?int $actorId = null): PaymentAllocation
    {
        $amount = round($amount, 2);

        if ($amount <= 0.0) {
            throw new InvalidArgumentException('Allocation amount must be greater than zero.');
        }

        if ($payment->status !== 'completed') {
            throw new InvalidArgumentException('Only a completed payment can be allocated.');
        }

        if ($this->allocatedAmount($payment) + $amount > round((float) $payment->amount, 2) + 0.0001) {
            throw new InvalidArgumentException('Allocation exceeds the payment amount.');
        }

        return PaymentAllocation::create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'status' => PaymentAllocation::STATUS_ACTIVE,
            'created_by' => $actorId,
        ]);
    }

    /**
     * The sum of an invoice's active allocations.
     */
    public function appliedTo(Invoice $invoice): float
    {
        return round((float) PaymentAllocation::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->sum('amount'), 2);
    }

    /**
     * The part of a payment not applied to any invoice (never below 0): the
     * excess of an overpayment, which was credited to the customer wallet.
     */
    public function unallocated(Payment $payment): float
    {
        return max(0.0, round((float) $payment->amount - $this->allocatedAmount($payment), 2));
    }

    /**
     * Reverse an allocation without deleting it.
     *
     * Idempotent by choice: reversing an already reversed allocation is a
     * no-op that returns the row unchanged. Only status, reversed_at and
     * reversal_reason are written; the amount is never touched.
     *
     * $actorId is accepted for callers that track who reversed it, but the
     * ledger schema has no reversed_by column, so it is not persisted.
     */
    public function reverse(PaymentAllocation $allocation, string $reason, ?int $actorId = null): PaymentAllocation
    {
        if ($allocation->status === PaymentAllocation::STATUS_REVERSED) {
            return $allocation;
        }

        $allocation->update([
            'status' => PaymentAllocation::STATUS_REVERSED,
            'reversed_at' => now(),
            'reversal_reason' => $reason,
        ]);

        return $allocation->refresh();
    }

    /**
     * Release up to $amount of an invoice's active allocations, newest first.
     *
     * Each released slice reverses the allocation and, when only part of it
     * was needed, reallocates the remainder to the same invoice, so the ledger
     * still sums to what the invoice actually keeps. Rows are never deleted
     * and the amount of an original allocation is never mutated: the reversal
     * plus the reallocation is the correction.
     *
     * Callers own any customer-credit posting; this method only moves
     * allocations and returns the total released, rounded to 2dp.
     */
    public function release(Invoice $invoice, float $amount, string $reason, ?int $actorId = null): float
    {
        $amount = round($amount, 2);

        if ($amount <= 0.0) {
            return 0.0;
        }

        return DB::transaction(function () use ($invoice, $amount, $reason, $actorId): float {
            $allocations = PaymentAllocation::query()
                ->where('invoice_id', $invoice->id)
                ->where('status', PaymentAllocation::STATUS_ACTIVE)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $remaining = $amount;
            $released = 0.0;

            foreach ($allocations as $allocation) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (float) $allocation->amount);

                $this->reverse($allocation, $reason, $actorId);

                $keep = round((float) $allocation->amount - $take, 2);

                if ($keep > 0) {
                    $this->allocate($allocation->payment, $invoice, $keep, $actorId);
                }

                $released += $take;
                $remaining -= $take;
            }

            return round($released, 2);
        });
    }

    /**
     * The sum of a payment's active allocations.
     */
    private function allocatedAmount(Payment $payment): float
    {
        return round((float) PaymentAllocation::query()
            ->where('payment_id', $payment->id)
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->sum('amount'), 2);
    }
}
