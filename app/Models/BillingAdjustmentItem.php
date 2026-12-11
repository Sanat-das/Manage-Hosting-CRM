<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a credit or debit note, with the GST breakdown computed at
 * note creation.
 *
 * The table carries no created_at / updated_at columns (like invoice_items),
 * so Eloquent's automatic timestamps are disabled.
 */
#[Fillable([
    'adjustment_id',
    'invoice_item_id',
    'description',
    'hsn_sac_code',
    'quantity',
    'unit_price',
    'total',
    'gst_enabled',
    'gst_rate',
    'gst_type',
    'cgst_rate',
    'cgst_amount',
    'sgst_rate',
    'sgst_amount',
    'igst_rate',
    'igst_amount',
])]
class BillingAdjustmentItem extends Model
{
    public $timestamps = false;

    protected $casts = [
        'unit_price' => 'decimal:2',
        'total' => 'decimal:2',
        'gst_enabled' => 'boolean',
        'gst_rate' => 'decimal:2',
        'cgst_rate' => 'decimal:2',
        'cgst_amount' => 'decimal:2',
        'sgst_rate' => 'decimal:2',
        'sgst_amount' => 'decimal:2',
        'igst_rate' => 'decimal:2',
        'igst_amount' => 'decimal:2',
    ];

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(BillingAdjustment::class, 'adjustment_id');
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class);
    }
}
