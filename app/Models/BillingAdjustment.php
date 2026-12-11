<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A credit or debit note raised against an invoice.
 *
 * The note snapshots the buyer details and the GST breakdown when it is
 * created, and is numbered per financial year when it is issued. Applying it
 * (reducing the receivable and crediting any excess to the wallet) is the
 * next step; this document only carries the header.
 */
#[Fillable([
    'adjustment_no',
    'type',
    'invoice_id',
    'customer_id',
    'adjustment_date',
    'reason',
    'status',
    'place_of_supply_code',
    'billing_name',
    'billing_address',
    'customer_gstin',
    'subtotal',
    'cgst_rate',
    'cgst_amount',
    'sgst_rate',
    'sgst_amount',
    'igst_rate',
    'igst_amount',
    'tax',
    'total',
    'receivable_reduction',
    'wallet_credit',
    'journal_entry_id',
    'linked_invoice_id',
    'issued_at',
    'applied_at',
    'cancelled_at',
    'created_by',
    'approved_by',
])]
class BillingAdjustment extends Model
{
    public const TYPE_CREDIT = 'credit';

    public const TYPE_DEBIT = 'debit';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_CANCELLED = 'cancelled';

    protected $casts = [
        'subtotal' => 'decimal:2',
        'cgst_rate' => 'decimal:2',
        'cgst_amount' => 'decimal:2',
        'sgst_rate' => 'decimal:2',
        'sgst_amount' => 'decimal:2',
        'igst_rate' => 'decimal:2',
        'igst_amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'receivable_reduction' => 'decimal:2',
        'wallet_credit' => 'decimal:2',
        'adjustment_date' => 'date',
        'issued_at' => 'datetime',
        'applied_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BillingAdjustmentItem::class, 'adjustment_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * The supplementary invoice a debit note settled into when it was applied.
     */
    public function linkedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'linked_invoice_id');
    }

    public function isCredit(): bool
    {
        return $this->type === self::TYPE_CREDIT;
    }

    public function isDebit(): bool
    {
        return $this->type === self::TYPE_DEBIT;
    }
}
