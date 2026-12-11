<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One side of a journal entry: a debit or a credit against a ledger account.
 *
 * Exactly one of debit/credit is greater than zero on every stored line;
 * JournalPostingService enforces it before writing.
 */
#[Fillable(['journal_entry_id', 'ledger_account_id', 'debit', 'credit', 'description'])]
class JournalLine extends Model
{
    protected $casts = [
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }
}
