<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One account in the billing journal's chart of accounts.
 *
 * The chart is seeded by the journal migration; accounts are referenced by
 * their stable four-digit code (e.g. 1100 Accounts Receivable) so posting
 * call sites never depend on an auto-increment id.
 */
#[Fillable(['code', 'name', 'type', 'is_active'])]
class LedgerAccount extends Model
{
    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
