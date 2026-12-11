<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One balanced double-entry journal entry for a billing event.
 *
 * Entries are append-only: posted once by JournalPostingService, they are
 * corrected by a reversal entry, never edited or deleted. (event, source)
 * is unique, which makes posting idempotent.
 */
#[Fillable(['entry_no', 'entry_date', 'event', 'source_type', 'source_id', 'memo', 'posted_at', 'created_by'])]
class JournalEntry extends Model
{
    protected $casts = [
        'entry_date' => 'date',
        'posted_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /**
     * The business document (invoice, payment, ...) that caused this entry.
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
