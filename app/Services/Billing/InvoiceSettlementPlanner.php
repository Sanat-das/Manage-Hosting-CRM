<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use Carbon\CarbonInterface;

/**
 * Pure settlement planner for payment-aware invoice edits.
 *
 * Given the edited total of an invoice and the money already recorded against
 * it, it decides the invoice's settled state after the edit and how much of
 * the allocation ledger must be released. It performs no database access and
 * writes nothing: the caller applies the result (updating the invoice,
 * releasing allocations through PaymentAllocationService and posting any
 * customer credit).
 *
 * Release is capped by what was actually allocated, so a legacy paid_amount
 * with no backing allocation never fabricates customer credit. The excess
 * that cannot be released stays visible in 'excess' for the caller and
 * reporting.
 */
class InvoiceSettlementPlanner
{
    /**
     * Plan the settled state of an invoice after its total changed.
     *
     * @param  float  $newTotal  The edited invoice total.
     * @param  float  $paidAmount  The money already recorded on the invoice.
     * @param  float  $appliedAmount  The sum of the invoice's active allocations.
     * @param  bool  $hasPayments  Whether any payment row exists for the invoice.
     * @param  string  $currentStatus  The invoice's status before the edit; kept when no money is applied, unless it is a money status (paid or partial), which falls back to sent.
     * @param  CarbonInterface|null  $existingPaidAt  The invoice's paid_at before the edit.
     * @param  string  $postedStatus  The status to keep when no money is involved.
     * @return array{total:float,paid_amount:float,outstanding:float,status:string,paid_at:CarbonInterface|null,release_allocations:float,customer_credit:float,excess:float}
     */
    public function plan(
        float $newTotal,
        float $paidAmount,
        float $appliedAmount,
        bool $hasPayments,
        string $currentStatus,
        ?CarbonInterface $existingPaidAt,
        string $postedStatus,
    ): array {
        $total = round(max(0, $newTotal), 2);
        $paid = round(max(0, $paidAmount), 2);
        $applied = round(max(0, $appliedAmount), 2);
        $hasMoney = $hasPayments || $paid > 0 || $applied > 0;

        if (! $hasMoney) {
            return [
                'total' => $total,
                'paid_amount' => 0.0,
                'outstanding' => $total,
                'status' => $postedStatus,
                'paid_at' => null,
                'release_allocations' => 0.0,
                'customer_credit' => 0.0,
                'excess' => 0.0,
            ];
        }

        $newPaid = min($total, $paid);
        $excess = round(max(0, $paid - $total), 2);
        $releasable = round(max(0, min($paid, $applied) - $total), 2);
        $release = round(min($releasable, $applied), 2);
        if ($newPaid >= $total) {
            $status = Invoice::STATUS_PAID;
        } elseif ($newPaid > 0) {
            $status = Invoice::STATUS_PARTIAL;
        } else {
            // A pending payment row with nothing applied is not a payment:
            // it must not erase the invoice's own state (an overdue invoice
            // stays overdue), but a money status it can no longer back
            // falls back to sent.
            $status = in_array($currentStatus, [Invoice::STATUS_PAID, Invoice::STATUS_PARTIAL], true)
                ? Invoice::STATUS_SENT
                : $currentStatus;
        }
        $paidAt = $status === Invoice::STATUS_PAID ? ($existingPaidAt ?? now()) : $existingPaidAt;

        return [
            'total' => $total,
            'paid_amount' => $newPaid,
            'outstanding' => round(max(0, $total - $newPaid), 2),
            'status' => $status,
            'paid_at' => $paidAt,
            'release_allocations' => $release,
            'customer_credit' => $release,
            'excess' => $excess,
        ];
    }
}
