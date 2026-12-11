<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One immutable entry in an invoice's financial version history.
 *
 * The application only ever inserts these rows: there is no update or delete
 * path (see the invoice_versions migration). `snapshot` is the full tracked
 * state of the invoice and its lines after the change; `changed_fields` is
 * the dot-path diff against the previous state.
 */
#[Fillable([
    'invoice_id',
    'version',
    'change_type',
    'reason',
    'actor_id',
    'snapshot',
    'changed_fields',
    'tax_impact',
    'payment_impact',
    'accounting_impact',
    'restored_from_version_id',
    'created_at',
])]
class InvoiceVersion extends Model
{
    public $timestamps = false;

    protected $casts = [
        'snapshot' => 'array',
        'changed_fields' => 'array',
        'tax_impact' => 'decimal:2',
        'payment_impact' => 'decimal:2',
        'accounting_impact' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
