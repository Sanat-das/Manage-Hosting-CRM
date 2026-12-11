<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer reassignment for an invoice.
 *
 * The document, the payment allocations that ride on it and the still-unused
 * overpayment credit linked to it move together to another customer. Payment
 * rows and allocation rows are never rewritten: the header changes hands
 * through the ordinary settlement engine (updateWithItems), which keeps the
 * money applied, recomputes GST for the new place of supply and appends the
 * financial version with the transfer reason.
 */
final class InvoiceTransferService
{
    /**
     * Reassign an invoice to another customer.
     *
     * Refused for an invoice already owned by the destination, a terminal
     * (void / cancelled / refunded) invoice, and an order-linked invoice (the
     * order owns that relationship).
     *
     * The overpayment credit linked to the invoice on the OLD customer is the
     * net of its wallet ledger for that invoice; it moves only when the old
     * customer still holds it (never past their available credit) and only
     * when $moveCredit asks for it. Two wallet rows record the movement, one
     * on each side, and both balances are adjusted.
     *
     * @return array{invoice: Invoice, credit_moved: float, from_customer_id: ?int, to_customer_id: int}
     *
     * @throws ValidationException when the invoice cannot be reassigned or the
     *                             linked credit was already used elsewhere
     */
    public function transfer(Invoice $invoice, Customer $to, string $reason, ?User $actor = null, bool $moveCredit = true): array
    {
        return DB::transaction(function () use ($invoice, $to, $reason, $actor, $moveCredit): array {
            // The invoice is the unit of money-truth: re-read it under lock so
            // the decision is made against the row as it is, not as the caller
            // last saw it.
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $fromId = $locked->customer_id !== null ? (int) $locked->customer_id : null;

            if ($fromId !== null && $fromId === (int) $to->id) {
                throw ValidationException::withMessages([
                    'customer_id' => 'The invoice already belongs to this customer.',
                ]);
            }

            if (! $locked->isFinanciallyEditable()) {
                throw ValidationException::withMessages([
                    'invoice' => 'A void, cancelled or refunded invoice cannot be reassigned.',
                ]);
            }

            if ($locked->order_id !== null) {
                throw ValidationException::withMessages([
                    'customer_id' => 'This invoice is tied to an order. Reassign the order, or raise a credit note and a new invoice instead.',
                ]);
            }

            // Lock both customer rows, always in id order: two transfers in
            // opposite directions between the same customers must not deadlock.
            $ids = array_values(array_unique(array_filter(
                [$fromId, (int) $to->id],
                static fn (?int $id): bool => $id !== null,
            )));
            sort($ids);

            $lockedCustomers = Customer::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $from = $fromId !== null ? $lockedCustomers->get($fromId) : null;
            $toCustomer = $lockedCustomers->get((int) $to->id);

            if ($toCustomer === null) {
                throw ValidationException::withMessages([
                    'customer_id' => 'The selected customer no longer exists.',
                ]);
            }

            // The overpayment credit this invoice generated on the old
            // customer: credit rows minus debit rows of its wallet ledger.
            $linked = 0.0;
            $available = 0.0;
            $creditToMove = 0.0;

            if ($from !== null) {
                $linked = (float) CustomerWallet::query()
                    ->where('customer_id', $from->id)
                    ->where('invoice_id', $locked->id)
                    ->where('balance_type', 'credit')
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END),0) - COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END),0) as net")
                    ->value('net');

                $linked = max(0, round($linked, 2));
                $available = max(0, round((float) $from->credit, 2));

                if ($moveCredit && $linked > $available + 0.001) {
                    throw ValidationException::withMessages([
                        'move_credit' => 'The credit from this invoice has already been used. Reconcile the customer wallet before transferring.',
                    ]);
                }

                $creditToMove = $moveCredit ? min($linked, $available) : 0.0;
            }

            // Rebuild the document from its stored lines: the ids let the
            // engine restore the per-line detail the payload does not carry
            // (product link, configuration, billed period). The line total is
            // what the GST engine taxes, so it rides along too.
            $items = $locked->items()
                ->orderBy('id')
                ->get()
                ->map(static fn ($item): array => [
                    'id' => (int) $item->id,
                    'description' => (string) $item->description,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'hsn_sac_code' => $item->hsn_sac_code,
                    'total' => (float) $item->total,
                ])
                ->all();

            $billing = app(BillingService::class);

            $invoiceData = [
                'customer_id' => (int) $toCustomer->id,
                'status' => (string) $locked->status,
                'billing_name' => $toCustomer->full_name,
                'billing_email' => $toCustomer->user?->email,
                'billing_address' => $toCustomer->user?->formatted_address,
                'shipping_address' => $toCustomer->user?->formatted_address,
                'customer_gstin' => $toCustomer->tax_id,
                // The document's own values: updateWithItems() derives the
                // total from them, and an absent amount would settle the
                // invoice at zero.
                'amount' => (float) $locked->amount,
                'discount' => (float) $locked->discount,
            ];

            // The settlement engine owns the header change: it keeps the
            // payments and allocations, recomputes GST for the new place of
            // supply and records the version with the transfer reason.
            $updated = $billing->updateWithItems(
                $locked,
                $invoiceData,
                $items,
                $billing->resolvePlaceOfSupply((int) $toCustomer->id),
                $reason,
            );

            if ($creditToMove > 0 && $from !== null) {
                CustomerWallet::create([
                    'customer_id' => $from->id,
                    'type' => 'debit',
                    'amount' => $creditToMove,
                    'balance_type' => 'credit',
                    'description' => 'Credit transferred to '.$toCustomer->full_name,
                    'invoice_id' => $locked->id,
                    'admin_user_id' => $actor?->id,
                ]);

                CustomerWallet::create([
                    'customer_id' => $toCustomer->id,
                    'type' => 'credit',
                    'amount' => $creditToMove,
                    'balance_type' => 'credit',
                    'description' => 'Credit transferred from '.$from->full_name,
                    'invoice_id' => $locked->id,
                    'admin_user_id' => $actor?->id,
                ]);

                $from->decrement('credit', $creditToMove);
                $toCustomer->increment('credit', $creditToMove);
            }

            return [
                'invoice' => $updated->fresh() ?? $updated,
                'credit_moved' => round($creditToMove, 2),
                'from_customer_id' => $fromId,
                'to_customer_id' => (int) $toCustomer->id,
            ];
        });
    }
}
