<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['invoice_no', 'invoice_date', 'customer_id', 'order_id', 'amount', 'tax', 'tax_rate', 'discount', 'total', 'round_off', 'gst_enabled', 'cgst_rate', 'cgst_amount', 'sgst_rate', 'sgst_amount', 'igst_rate', 'igst_amount', 'status', 'due_date', 'paid_at', 'notes', 'paid_amount', 'last_reminder_at', 'reminder_count', 'place_of_supply_code', 'billing_name', 'billing_email', 'billing_address', 'shipping_address', 'customer_gstin', 'seller_gstin', 'seller_state_code', 'payment_terms', 'reference', 'remarks', 'irn', 'irn_status', 'ack_no', 'ack_date', 'qr_code', 'irn_generated_at', 'irn_cancelled_at', 'irn_cancel_reason', 'gstr1_period', 'gstr1_status', 'gstr1_reported_at', 'amendment_of_invoice_id'])]
class Invoice extends Model
{
    /**
     * Attribute casts. NOTE: previously declared via #[Cast(...)] class
     * attributes, which Eloquent's getCasts() (HasAttributes) does not read —
     * casts only resolve from the $casts property. Converted so date/datetime
     * columns (due_date, paid_at) actually hydrate as Carbon instances.
     */
    protected $casts = [
        'amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
        'round_off' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'cgst_rate' => 'decimal:2',
        'cgst_amount' => 'decimal:2',
        'sgst_rate' => 'decimal:2',
        'sgst_amount' => 'decimal:2',
        'igst_rate' => 'decimal:2',
        'igst_amount' => 'decimal:2',
        'gst_enabled' => 'boolean',
        'reminder_count' => 'integer',
        'invoice_date' => 'date',
        'due_date' => 'date',
        'paid_at' => 'datetime',
        'last_reminder_at' => 'datetime',
        'ack_date' => 'datetime',
        'irn_generated_at' => 'datetime',
        'irn_cancelled_at' => 'datetime',
        'gstr1_reported_at' => 'datetime',
    ];

    /**
     * Invoice statuses — 7-value superset (decisions.md #1). The reference keeps
     * a 5-value PHP enum (draft/sent/paid/overdue/cancelled) but markPaid and
     * reconciliation write 'partial' and the DB enum adds 'void'; the port uses
     * plain string constants on the model.
     */
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_VOID = 'void';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SENT => 'Sent',
        self::STATUS_PAID => 'Paid',
        self::STATUS_OVERDUE => 'Overdue',
        self::STATUS_PARTIAL => 'Partial',
        self::STATUS_VOID => 'Void',
        self::STATUS_CANCELLED => 'Cancelled',
        self::STATUS_REFUNDED => 'Refunded',
    ];

    /**
     * Statuses only a money movement may set: a payment settles an invoice
     * (paid), a partial payment leaves it partly settled (partial) and a
     * refund reverses it (refunded).
     *
     * Each carries side effects the edit form must not fake — paid_amount and
     * paid_at, the InvoicePaid event that advances the linked order, and the
     * wallet credit a refund writes. They are reachable through the payment
     * and refund actions, never through editing.
     */
    public const MONEY_STATUSES = [
        self::STATUS_PAID,
        self::STATUS_PARTIAL,
        self::STATUS_REFUNDED,
    ];

    /**
     * Allowed status transitions from each current status. Only these statuses
     * may be selected when editing an invoice; amounts are locked (see
     * isAmountLocked) so status is the only mutable field once money moved.
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_SENT, self::STATUS_CANCELLED, self::STATUS_VOID],
        self::STATUS_SENT => [self::STATUS_DRAFT, self::STATUS_OVERDUE, self::STATUS_PAID, self::STATUS_CANCELLED, self::STATUS_VOID],
        self::STATUS_OVERDUE => [self::STATUS_SENT, self::STATUS_PAID, self::STATUS_CANCELLED, self::STATUS_VOID],
        // No VOID from partial: money already moved, and voiding would strand
        // the payments. Settle or refund it instead.
        self::STATUS_PARTIAL => [self::STATUS_PAID, self::STATUS_REFUNDED, self::STATUS_OVERDUE],
        self::STATUS_PAID => [self::STATUS_REFUNDED],
        self::STATUS_VOID => [self::STATUS_DRAFT],
        self::STATUS_CANCELLED => [self::STATUS_DRAFT],
    ];

    /**
     * Whether the invoice's amounts are locked and only status/due_date/notes
     * may be edited: once any payment exists (paid_amount > 0 or a payments
     * row) or the status is a terminal/settled one, the line items and totals
     * must stay frozen.
     */
    public function isAmountLocked(): bool
    {
        return (float) $this->paid_amount > 0
            || $this->payments()->exists()
            || in_array($this->status, [self::STATUS_PAID, self::STATUS_PARTIAL, self::STATUS_VOID, self::STATUS_CANCELLED, self::STATUS_REFUNDED], true);
    }

    /**
     * Whether any money has been recorded against this invoice: a positive
     * paid_amount, or at least one payment row (a pending gateway row counts
     * too — money is on its way).
     */
    public function hasPayments(): bool
    {
        return (float) $this->paid_amount > 0 || $this->payments()->exists();
    }

    /**
     * Whether the invoice's financial details may still be edited: everything
     * except the terminal statuses void, cancelled and refunded, whose amounts
     * are history and are changed by reissuing or adjusting, never rewriting.
     */
    public function isFinanciallyEditable(): bool
    {
        return ! in_array($this->status, [self::STATUS_VOID, self::STATUS_CANCELLED, self::STATUS_REFUNDED], true);
    }

    /**
     * Whether an edit must go through the settlement path: the invoice is
     * financially editable and either has no payments (the ordinary edit) or
     * the edit posts financial input that has to be reconciled against the
     * payments already recorded.
     */
    public function requiresSettlementPath(bool $hasFinancialInput): bool
    {
        return $this->isFinanciallyEditable() && (! $this->hasPayments() || $hasFinancialInput);
    }

    /**
     * Statuses selectable when editing: the current status plus every allowed
     * transition. The current status is always kept first.
     *
     * @return array<string,string> status => label
     */
    public function allowedStatusTransitions(): array
    {
        $statuses = [$this->status => self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status)];

        foreach (self::STATUS_TRANSITIONS[$this->status] ?? [] as $status) {
            $statuses[$status] = self::STATUS_LABELS[$status] ?? ucfirst((string) $status);
        }

        return $statuses;
    }

    /**
     * Statuses an editor may set directly: the current status plus every
     * allowed transition that is NOT a money status (see MONEY_STATUSES).
     *
     * The current status is always offered — a settled invoice keeps its own
     * status as the no-op choice — but the money statuses are never offered as
     * a TARGET, so editing can never mark an invoice paid or refunded
     * without the money moving. Those go through the payment and refund
     * actions, which also write paid_amount, the InvoicePaid event and the
     * wallet credit.
     *
     * @return array<string,string> status => label
     */
    public function editableStatusTransitions(): array
    {
        $statuses = [$this->status => self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status)];

        foreach (self::STATUS_TRANSITIONS[$this->status] ?? [] as $status) {
            if (in_array($status, self::MONEY_STATUSES, true)) {
                continue;
            }

            $statuses[$status] = self::STATUS_LABELS[$status] ?? ucfirst((string) $status);
        }

        return $statuses;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    // ─── Billing status helpers ────────────────────────────────────

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isSent(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isPartial(): bool
    {
        return $this->status === self::STATUS_PARTIAL;
    }

    public function isOverdue(): bool
    {
        return $this->status === self::STATUS_OVERDUE;
    }

    public function isVoid(): bool
    {
        return $this->status === self::STATUS_VOID;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * Whether the invoice is settled, i.e. status 'paid' or the accumulated
     * paid_amount has reached the total.
     */
    public function isFullyPaid(): bool
    {
        return $this->isPaid() || (float) $this->paid_amount >= (float) $this->total;
    }

    /**
     * Outstanding balance (never negative).
     */
    public function dueAmount(): float
    {
        return max(0.0, (float) $this->total - (float) $this->paid_amount);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    /**
     * GST breakdown accessor: the summed CGST/SGST/IGST amounts and rates plus
     * the tax treatment type ('intra' / 'inter' / 'na').
     *
     * @return array{tax:float,cgst:float,cgst_rate:?float,sgst:float,sgst_rate:?float,igst:float,igst_rate:?float,type:string}
     */
    public function getGstBreakdownAttribute(): array
    {
        $tax = (float) ($this->tax ?? 0);
        $cgst = (float) ($this->cgst_amount ?? 0);
        $sgst = (float) ($this->sgst_amount ?? 0);
        $igst = (float) ($this->igst_amount ?? 0);

        $type = $tax <= 0 ? 'na' : ($igst > 0 ? 'inter' : 'intra');

        return [
            'tax' => $tax,
            'cgst' => $cgst,
            'cgst_rate' => $this->cgst_rate !== null ? (float) $this->cgst_rate : null,
            'sgst' => $sgst,
            'sgst_rate' => $this->sgst_rate !== null ? (float) $this->sgst_rate : null,
            'igst' => $igst,
            'igst_rate' => $this->igst_rate !== null ? (float) $this->igst_rate : null,
            'type' => $type,
        ];
    }

    // ─── GST reporting state (e-invoice / GSTR-1) ─────────────────

    /**
     * Whether an IRN has been recorded on this invoice at all: the IRN is
     * present and its status is anything but not_applicable.
     */
    public function hasIrn(): bool
    {
        return $this->irn !== null && $this->irn_status !== 'not_applicable';
    }

    /**
     * Whether the IRN is currently valid: generated by the IRP and not since
     * cancelled.
     */
    public function hasGeneratedIrn(): bool
    {
        return $this->irn_status === 'generated' && $this->irn !== null;
    }

    /**
     * Whether the invoice has been carried in a GSTR-1 return (reported or
     * filed).
     */
    public function isGstReported(): bool
    {
        return $this->gstr1_status !== 'not_reported';
    }

    /**
     * Whether the GST-relevant document fields are frozen: a generated IRN
     * exists, or GSTR-1 already carries the invoice.
     */
    public function isGstLocked(): bool
    {
        return $this->hasGeneratedIrn() || $this->isGstReported();
    }

    /**
     * The invoice fields that feed the IRN/GSTR-1 record, and are therefore
     * frozen while isGstLocked() is true; empty otherwise.
     *
     * Editing any of them after reporting would leave the IRP and the filed
     * return stating something the document no longer says, so corrections go
     * through a credit/debit note, an IRN cancellation or a reissue instead.
     *
     * @return array<int,string>
     */
    public function gstLockedFields(): array
    {
        if (! $this->isGstLocked()) {
            return [];
        }

        return [
            'invoice_no',
            'invoice_date',
            'customer_id',
            'customer_gstin',
            'billing_name',
            'billing_email',
            'billing_address',
            'shipping_address',
            'place_of_supply_code',
            'amount',
            'tax',
            'discount',
            'total',
            'items',
        ];
    }
}
