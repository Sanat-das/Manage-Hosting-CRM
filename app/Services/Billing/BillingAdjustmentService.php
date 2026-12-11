<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\OrderNumberService;
use App\Support\AppSettings;
use App\Support\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Credit and debit note documents.
 *
 * create() snapshots the invoice's buyer details, derives each line total
 * from quantity × unit price and computes GST through GstTaxService using the
 * document's place of supply. issue() assigns the financial-year document
 * number (CN-2627-00001 / DN-2627-00001). applyCreditNote() settles the
 * receivable through the wallet/payment engine and posts the journal.
 */
class BillingAdjustmentService
{
    /**
     * Create a draft credit or debit note for an invoice.
     *
     * @param  array  $data  adjustment_date (optional), reason (optional).
     * @param  array<int, array{description: string, quantity?: int|string, unit_price?: int|float|string, hsn_sac_code?: ?string, invoice_item_id?: ?int, total?: int|float|string}>  $items
     *
     * @throws ValidationException when the type is unknown, the invoice is
     *                             terminal, or the items are missing/invalid
     */
    public function create(Invoice $invoice, string $type, array $data, array $items, ?int $actorId = null): BillingAdjustment
    {
        if (! in_array($type, [BillingAdjustment::TYPE_CREDIT, BillingAdjustment::TYPE_DEBIT], true)) {
            throw ValidationException::withMessages([
                'type' => 'The type must be credit or debit.',
            ]);
        }

        if (in_array($invoice->status, [Invoice::STATUS_VOID, Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED], true)) {
            throw ValidationException::withMessages([
                'invoice' => 'A credit or debit note cannot be raised on a void, cancelled or refunded invoice.',
            ]);
        }

        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => 'At least one item is required.',
            ]);
        }

        $customer = $invoice->customer;

        $placeOfSupply = $invoice->place_of_supply_code
            ?: app(BillingService::class)->resolvePlaceOfSupply((int) $invoice->customer_id);

        $preparedItems = $this->prepareItems($items);

        $computed = GstTaxService::computeInvoiceTaxes(
            $preparedItems,
            GstTaxService::loadSettings(GstSetting::find(1)),
            $placeOfSupply,
        );

        $subtotal = 0.0;

        foreach ($computed['items'] as $line) {
            $subtotal += (float) $line['total'];
        }

        $subtotal = round($subtotal, 2);
        $invoiceTax = $computed['invoice'];
        $tax = (float) $invoiceTax['tax'];

        $adjustmentDate = CarbonImmutable::today('Asia/Kolkata');

        if (isset($data['adjustment_date']) && $data['adjustment_date'] !== '') {
            $adjustmentDate = CarbonImmutable::parse((string) $data['adjustment_date'])->startOfDay();
        }

        return DB::transaction(function () use ($invoice, $type, $data, $computed, $subtotal, $invoiceTax, $tax, $placeOfSupply, $customer, $adjustmentDate, $actorId): BillingAdjustment {
            $adjustment = BillingAdjustment::create([
                'type' => $type,
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'adjustment_date' => $adjustmentDate->toDateString(),
                'reason' => $data['reason'] ?? null,
                'status' => BillingAdjustment::STATUS_DRAFT,
                'place_of_supply_code' => $placeOfSupply,
                'billing_name' => $customer?->full_name,
                'billing_address' => $customer?->user?->formatted_address,
                'customer_gstin' => $customer?->tax_id,
                'subtotal' => $subtotal,
                'cgst_rate' => $invoiceTax['cgst_rate'],
                'cgst_amount' => $invoiceTax['cgst_amount'],
                'sgst_rate' => $invoiceTax['sgst_rate'],
                'sgst_amount' => $invoiceTax['sgst_amount'],
                'igst_rate' => $invoiceTax['igst_rate'],
                'igst_amount' => $invoiceTax['igst_amount'],
                'tax' => $tax,
                'total' => round($subtotal + $tax, 2),
                'created_by' => $actorId ?? auth()->id(),
            ]);

            foreach ($computed['items'] as $line) {
                $adjustment->items()->create([
                    'invoice_item_id' => $line['invoice_item_id'] ?? null,
                    'description' => $line['description'],
                    'hsn_sac_code' => $line['hsn_sac_code'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'total' => $line['total'],
                    'gst_enabled' => (bool) $line['gst_enabled'],
                    'gst_rate' => $line['gst_rate'],
                    'gst_type' => $line['gst_type'],
                    'cgst_rate' => $line['cgst_rate'],
                    'cgst_amount' => $line['cgst_amount'],
                    'sgst_rate' => $line['sgst_rate'],
                    'sgst_amount' => $line['sgst_amount'],
                    'igst_rate' => $line['igst_rate'],
                    'igst_amount' => $line['igst_amount'],
                ]);
            }

            return $adjustment->load('items');
        });
    }

    /**
     * Issue a draft note: assign its financial-year number and freeze it.
     *
     * No journal entry is posted and the invoice is not touched here; that
     * belongs to the application step.
     *
     * @throws ValidationException when the note is not a draft
     */
    public function issue(BillingAdjustment $adjustment, ?int $actorId = null): BillingAdjustment
    {
        if ($adjustment->status !== BillingAdjustment::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'status' => 'Only a draft note can be issued.',
            ]);
        }

        return DB::transaction(function () use ($adjustment, $actorId): BillingAdjustment {
            $locked = BillingAdjustment::query()
                ->whereKey($adjustment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== BillingAdjustment::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => 'Only a draft note can be issued.',
                ]);
            }

            $locked->adjustment_no = app(OrderNumberService::class)->nextForFinancialYear(
                $locked->isCredit() ? 'CN' : 'DN',
                $locked->adjustment_date,
            );
            $locked->status = BillingAdjustment::STATUS_ISSUED;
            $locked->issued_at = now();
            $locked->approved_by = $actorId ?? auth()->id();
            $locked->save();

            return $locked;
        });
    }

    /**
     * Cancel a draft or issued note that has not moved money.
     *
     * A cancelled note is terminal: it keeps its number (when issued) and its
     * amounts, and can never be applied. An applied note has already touched
     * the receivable or the wallet, so it must be corrected with an opposite
     * note instead.
     *
     * @throws ValidationException when the reason is blank or the note is not
     *                             a draft or issued note
     */
    public function cancel(BillingAdjustment $adjustment, string $reason, ?int $actorId = null): BillingAdjustment
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($adjustment, $reason, $actorId): BillingAdjustment {
            $note = BillingAdjustment::query()
                ->whereKey($adjustment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A cancellation reason is required.',
                ]);
            }

            if ($note->status === BillingAdjustment::STATUS_APPLIED) {
                throw ValidationException::withMessages([
                    'status' => 'An applied note cannot be cancelled. Raise an opposite note to correct it.',
                ]);
            }

            if ($note->status === BillingAdjustment::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => 'This note is already cancelled.',
                ]);
            }

            if (! in_array($note->status, [BillingAdjustment::STATUS_DRAFT, BillingAdjustment::STATUS_ISSUED], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Only a draft or issued note can be cancelled.',
                ]);
            }

            // cancellation_reason is not in the model's fillable set, so the
            // attributes are assigned directly.
            $note->status = BillingAdjustment::STATUS_CANCELLED;
            $note->cancelled_at = now();
            $note->cancellation_reason = $reason;
            $note->save();

            $label = $note->isCredit() ? 'Credit note' : 'Debit note';

            app(AuditRecorder::class)->activity(
                'billing_adjustment.cancelled',
                null,
                [
                    'adjustment_no' => $note->adjustment_no,
                    'type' => $note->type,
                    'reason' => $reason,
                    'actor' => $actorId,
                ],
                "{$label} ".($note->adjustment_no ?? '(draft)')." cancelled: {$reason}",
                $note,
                $actorId,
            );

            return $note->fresh();
        });
    }

    /**
     * Apply an issued credit note to its invoice.
     *
     * The note is credited to the customer's wallet in full ($total), then the
     * part the invoice can still use is spent from that wallet as a wallet
     * payment. What remains in the wallet is the excess:
     *
     *   note journal   debit  Sales Returns / GST Output, credit Customer Credits
     *   wallet payment debit  Customer Credits, credit Accounts Receivable
     *
     * so the combined entries leave exactly the excess in Customer Credits and
     * reduce Accounts Receivable by the applied amount. The note records both
     * parts (receivable_reduction, wallet_credit) and the journal entry.
     *
     * @throws ValidationException when the note is not an issued credit note,
     *                             or it has no customer to credit
     */
    public function applyCreditNote(BillingAdjustment $adjustment, ?int $actorId = null): BillingAdjustment
    {
        return DB::transaction(function () use ($adjustment, $actorId): BillingAdjustment {
            $note = BillingAdjustment::query()
                ->whereKey($adjustment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $note->isCredit() || $note->status !== BillingAdjustment::STATUS_ISSUED) {
                throw ValidationException::withMessages([
                    'status' => 'Only an issued credit note can be applied.',
                ]);
            }

            $invoice = Invoice::query()
                ->whereKey($note->invoice_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $invoice->isFinanciallyEditable()) {
                throw ValidationException::withMessages([
                    'invoice' => 'A credit or debit note cannot be applied to a void, cancelled or refunded invoice.',
                ]);
            }

            $customer = $note->customer_id !== null
                ? Customer::query()->whereKey($note->customer_id)->lockForUpdate()->first()
                : null;

            $due = max(0, round($invoice->dueAmount(), 2));
            $total = round((float) $note->total, 2);
            $reduce = min($total, $due);
            $excess = round($total - $reduce, 2);

            if ($total > 0 && $customer === null) {
                throw ValidationException::withMessages([
                    'customer' => 'The credit note has no customer to credit.',
                ]);
            }

            if ($total > 0) {
                $customer->increment('credit', $total);

                CustomerWallet::create([
                    'customer_id' => $customer->id,
                    'type' => 'credit',
                    'amount' => $total,
                    'balance_type' => 'credit',
                    'description' => "Credit note {$note->adjustment_no}",
                    'invoice_id' => $invoice->id,
                ]);
            }

            if ($reduce > 0) {
                app(BillingService::class)->recordPayment($invoice->id, $reduce, 'wallet', (string) $note->adjustment_no);
            }

            $journalEntry = null;

            if ($total > 0) {
                $subtotal = round((float) $note->subtotal, 2);
                $cgst = round((float) $note->cgst_amount, 2);
                $sgst = round((float) $note->sgst_amount, 2);
                $igst = round((float) $note->igst_amount, 2);

                $lines = [];

                if ($subtotal > 0) {
                    $lines[] = ['account' => '4200', 'debit' => $subtotal, 'credit' => 0];
                }

                foreach (['2100' => $cgst, '2110' => $sgst, '2120' => $igst] as $account => $amount) {
                    if ($amount > 0) {
                        $lines[] = ['account' => $account, 'debit' => $amount, 'credit' => 0];
                    }
                }

                $lines[] = ['account' => '1300', 'debit' => 0, 'credit' => $total];

                // The header total is the rounded sum of the rounded components,
                // so the two can differ by a paisa. The chart's Round-off
                // account absorbs that, keeping the entry balanced.
                $roundOff = round($total - ($subtotal + $cgst + $sgst + $igst), 2);

                if ($roundOff > 0) {
                    $lines[] = ['account' => '4900', 'debit' => $roundOff, 'credit' => 0];
                } elseif ($roundOff < 0) {
                    $lines[] = ['account' => '4900', 'debit' => 0, 'credit' => abs($roundOff)];
                }

                $journalEntry = app(JournalPostingService::class)->post(
                    'credit_note_applied',
                    $note,
                    $note->adjustment_date,
                    $lines,
                    "Credit note {$note->adjustment_no} applied to {$invoice->invoice_no}",
                    $actorId,
                );
            }

            $note->update([
                'status' => BillingAdjustment::STATUS_APPLIED,
                'applied_at' => now(),
                'receivable_reduction' => $reduce,
                'wallet_credit' => $excess,
                'journal_entry_id' => $journalEntry?->id,
            ]);

            return $note->fresh();
        });
    }

    /**
     * Apply an issued debit note by raising its supplementary invoice.
     *
     * The note settles as a linked invoice that amends the original: it
     * carries the note's customer, lines and value, and the debit-note
     * journal debits Accounts Receivable against Sales Revenue and GST
     * Output. The original invoice is never changed.
     *
     * @throws ValidationException when the note is not an issued debit note,
     *                             or it has no customer to bill
     */
    public function applyDebitNote(BillingAdjustment $adjustment, ?int $actorId = null): BillingAdjustment
    {
        return DB::transaction(function () use ($adjustment, $actorId): BillingAdjustment {
            $note = BillingAdjustment::query()
                ->whereKey($adjustment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $note->isDebit() || $note->status !== BillingAdjustment::STATUS_ISSUED) {
                throw ValidationException::withMessages([
                    'status' => 'Only an issued debit note can be applied.',
                ]);
            }

            $original = Invoice::query()
                ->whereKey($note->invoice_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $original->isFinanciallyEditable()) {
                throw ValidationException::withMessages([
                    'invoice' => 'A credit or debit note cannot be applied to a void, cancelled or refunded invoice.',
                ]);
            }

            $customer = $note->customer_id !== null
                ? Customer::query()->whereKey($note->customer_id)->lockForUpdate()->first()
                : null;

            if ($customer === null) {
                throw ValidationException::withMessages([
                    'customer' => 'The debit note has no customer to bill.',
                ]);
            }

            $placeOfSupply = $note->place_of_supply_code
                ?: app(BillingService::class)->resolvePlaceOfSupply((int) $note->customer_id);

            $noteSubtotal = round((float) $note->subtotal, 2);
            $noteTax = round((float) $note->tax, 2);
            $noteTotal = round((float) $note->total, 2);

            // The supplementary invoice is the note's document of record: its
            // financial fields are copied from the note's frozen snapshot, never
            // recomputed from the CURRENT GST settings. A rate change (or the
            // GST toggle) between issue and apply would otherwise make the
            // invoice state a different tax than the note and its journal.
            $invoice = Invoice::create([
                'invoice_no' => app(BillingService::class)->generateNumber($note->adjustment_date),
                'customer_id' => $note->customer_id,
                // Deliberately no order: the note bills an amount and must not
                // move an order or a billing schedule.
                'order_id' => null,
                'invoice_date' => $note->adjustment_date->toDateString(),
                'status' => Invoice::STATUS_SENT,
                'due_date' => now()->addDays(max(0, (int) AppSettings::get('due_days', '7')))->toDateString(),
                'notes' => "Debit note {$note->adjustment_no} for invoice {$original->invoice_no}",
                'place_of_supply_code' => $placeOfSupply,
                'billing_name' => $note->billing_name,
                // The note snapshots no email: the original invoice's frozen
                // buyer email is the only historical value available.
                'billing_email' => $original->billing_email,
                'billing_address' => $note->billing_address,
                'customer_gstin' => $note->customer_gstin,
                'seller_gstin' => $original->seller_gstin,
                'seller_state_code' => $original->seller_state_code,
                'amount' => $noteSubtotal,
                'tax' => $noteTax,
                'discount' => 0,
                'total' => $noteTotal,
                'gst_enabled' => $noteTax > 0,
                'tax_rate' => $noteSubtotal > 0 ? round($noteTax / $noteSubtotal * 100, 2) : 0,
                'cgst_rate' => $note->cgst_rate,
                'cgst_amount' => (float) $note->cgst_amount,
                'sgst_rate' => $note->sgst_rate,
                'sgst_amount' => (float) $note->sgst_amount,
                'igst_rate' => $note->igst_rate,
                'igst_amount' => (float) $note->igst_amount,
                'paid_amount' => 0,
                'amendment_of_invoice_id' => $original->id,
            ]);

            foreach ($note->items as $item) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'product_id' => null,
                    'order_item_id' => null,
                    'description' => (string) $item->description,
                    'hsn_sac_code' => $item->hsn_sac_code,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'total' => (float) $item->total,
                    'gst_enabled' => (bool) $item->gst_enabled,
                    'gst_rate' => $item->gst_rate,
                    'gst_type' => $item->gst_type,
                    'cgst_rate' => $item->cgst_rate,
                    'cgst_amount' => $item->cgst_amount,
                    'sgst_rate' => $item->sgst_rate,
                    'sgst_amount' => $item->sgst_amount,
                    'igst_rate' => $item->igst_rate,
                    'igst_amount' => $item->igst_amount,
                ]);
            }

            app(InvoiceVersionRecorder::class)->record(
                $invoice,
                InvoiceVersionRecorder::TYPE_CREATED,
                [],
                'Debit note '.$note->adjustment_no.' settled as a supplementary invoice',
                auth()->id(),
            );

            $journalEntry = null;
            $total = round((float) $note->total, 2);

            if ($total > 0) {
                $subtotal = round((float) $note->subtotal, 2);
                $cgst = round((float) $note->cgst_amount, 2);
                $sgst = round((float) $note->sgst_amount, 2);
                $igst = round((float) $note->igst_amount, 2);

                $lines = [
                    ['account' => '1100', 'debit' => $total, 'credit' => 0],
                ];

                if ($subtotal > 0) {
                    $lines[] = ['account' => '4000', 'debit' => 0, 'credit' => $subtotal];
                }

                foreach (['2100' => $cgst, '2110' => $sgst, '2120' => $igst] as $account => $amount) {
                    if ($amount > 0) {
                        $lines[] = ['account' => $account, 'debit' => 0, 'credit' => $amount];
                    }
                }

                // The header total is the rounded sum of the rounded
                // components, so the two can differ by a paisa. The chart's
                // Round-off account absorbs that on the side that closes the
                // gap, keeping the entry balanced.
                $roundOff = round($total - ($subtotal + $cgst + $sgst + $igst), 2);

                if ($roundOff > 0) {
                    $lines[] = ['account' => '4900', 'debit' => 0, 'credit' => $roundOff];
                } elseif ($roundOff < 0) {
                    $lines[] = ['account' => '4900', 'debit' => abs($roundOff), 'credit' => 0];
                }

                $journalEntry = app(JournalPostingService::class)->post(
                    'debit_note_applied',
                    $note,
                    $note->adjustment_date,
                    $lines,
                    "Debit note {$note->adjustment_no} for {$original->invoice_no}",
                    $actorId,
                );
            }

            $note->update([
                'status' => BillingAdjustment::STATUS_APPLIED,
                'applied_at' => now(),
                'linked_invoice_id' => $invoice->id,
                'journal_entry_id' => $journalEntry?->id,
            ]);

            return $note->fresh();
        });
    }

    /**
     * Normalize the posted lines: the total is always quantity × unit price,
     * never a posted one.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{description: string, hsn_sac_code: ?string, invoice_item_id: ?int, quantity: int, unit_price: float, total: float}>
     *
     * @throws ValidationException
     */
    private function prepareItems(array $items): array
    {
        $prepared = [];

        foreach (array_values($items) as $index => $item) {
            $description = trim((string) ($item['description'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            $unitPrice = (float) ($item['unit_price'] ?? 0);

            if ($description === '') {
                throw ValidationException::withMessages([
                    "items.{$index}.description" => 'Each item needs a description.',
                ]);
            }

            if ($quantity < 1) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => 'The quantity must be at least 1.',
                ]);
            }

            if ($unitPrice < 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_price" => 'The unit price cannot be negative.',
                ]);
            }

            $prepared[] = [
                'description' => $description,
                'hsn_sac_code' => $item['hsn_sac_code'] ?? null,
                'invoice_item_id' => isset($item['invoice_item_id']) ? (int) $item['invoice_item_id'] : null,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total' => round($quantity * $unitPrice, 2),
            ];
        }

        return $prepared;
    }
}
