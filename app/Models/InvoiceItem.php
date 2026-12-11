<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['invoice_id', 'product_id', 'order_item_id', 'description', 'hsn_sac_code', 'quantity', 'unit_price', 'total', 'billed_due_date', 'billed_cycle_months', 'config_options', 'gst_enabled', 'gst_rate', 'tax_rate_override', 'gst_type', 'cgst_rate', 'cgst_amount', 'sgst_rate', 'sgst_amount', 'igst_rate', 'igst_amount'])]
class InvoiceItem extends Model
{
    protected $casts = [
        'unit_price' => 'decimal:2',
        'total' => 'decimal:2',
        // The order line this billed period belongs to (null on hand-written
        // lines and on rows created before the link existed).
        'order_item_id' => 'integer',
        // The billing period this line billed, when it advanced a schedule:
        // the due date it covered and the cycle that was applied. Null on
        // lines that never moved a schedule.
        'billed_due_date' => 'date',
        'billed_cycle_months' => 'integer',
        // Snapshot of the configurable options this line bills for, copied
        // from the order item when the invoice is raised.
        'config_options' => 'array',
        'gst_enabled' => 'boolean',
        'gst_rate' => 'decimal:2',
        // An explicit per-line rate; null means "use the automatic rate".
        'tax_rate_override' => 'decimal:2',
        'cgst_rate' => 'decimal:2',
        'cgst_amount' => 'decimal:2',
        'sgst_rate' => 'decimal:2',
        'sgst_amount' => 'decimal:2',
        'igst_rate' => 'decimal:2',
        'igst_amount' => 'decimal:2',
    ];

    /**
     * The reference invoice_items table (schema.sql L202) has no created_at /
     * updated_at columns — disable Eloquent's automatic timestamps so inserts
     * don't reference the missing columns.
     */
    public $timestamps = false;

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
