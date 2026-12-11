<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One slice of a completed payment applied to an invoice.
 *
 * The application only ever inserts these rows and, through
 * PaymentAllocationService::reverse(), flips them to reversed: an allocation
 * is never deleted and its amount never changes. The row is the traceable
 * link between a payment and the invoice it settled.
 */
#[Fillable([
    'payment_id',
    'invoice_id',
    'amount',
    'status',
    'reversed_at',
    'reversal_reason',
    'created_by',
])]
class PaymentAllocation extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVERSED = 'reversed';

    protected $casts = [
        'amount' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
