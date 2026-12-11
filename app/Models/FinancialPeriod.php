<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An accounting period.
 *
 * Invoices belong to the period their document date falls in. While a period
 * is locked or closed its invoices' financial fields are frozen; corrections
 * go through an authorized adjustment (accounting.reopen_period).
 */
#[Fillable(['name', 'start_date', 'end_date', 'status', 'locked_at', 'closed_at', 'locked_by', 'notes'])]
class FinancialPeriod extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_CLOSED = 'closed';

    public const LABELS = [
        self::STATUS_OPEN => 'Open',
        self::STATUS_LOCKED => 'Locked',
        self::STATUS_CLOSED => 'Closed',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'locked_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isLocked(): bool
    {
        return $this->status === self::STATUS_LOCKED;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /**
     * Periods whose date range contains the given day.
     */
    public function scopeForDate(Builder $query, CarbonInterface|string $date): Builder
    {
        $day = Carbon::parse($date)->toDateString();

        return $query
            ->whereDate('start_date', '<=', $day)
            ->whereDate('end_date', '>=', $day);
    }

    /**
     * The user who locked the period, when it was locked through the service.
     */
    public function lockers(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
