<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Services\OrderNumberService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes balanced double-entry journal entries for billing events.
 *
 * Posting is idempotent per (source document, event): the first call writes an
 * entry, every later call returns that same entry unchanged. That is what lets
 * a retried or duplicated billing action post at most once. The database's
 * unique index on (source_type, source_id, event) covers a race between two
 * simultaneous posts; the loser re-reads the winner's entry.
 *
 * Entries are never updated or deleted. A mistake is corrected with reverse(),
 * which posts the mirrored entry and leaves the original untouched.
 */
class JournalPostingService
{
    /**
     * Post one balanced journal entry for a business event.
     *
     * Each line is ['account' => '1100', 'debit' => 0, 'credit' => 0,
     * 'description' => null]. Account is the ledger account code; exactly one
     * of debit/credit must be greater than zero per line and the totals must
     * balance.
     *
     * @param  array<int, array{account: string, debit?: int|float|string, credit?: int|float|string, description?: ?string}>  $lines
     *
     * @throws InvalidArgumentException when there are fewer than two lines, a
     *                                  line is malformed, an account code is
     *                                  unknown or the entry is unbalanced.
     */
    public function post(
        string $event,
        Model $source,
        CarbonInterface $entryDate,
        array $lines,
        ?string $memo = null,
        ?int $actorId = null,
    ): JournalEntry {
        $existing = $this->findExisting($source, $event);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($event, $source, $entryDate, $lines, $memo, $actorId): JournalEntry {
                // Re-check under the transaction: a concurrent post may have
                // committed between the fast-path read above and this point.
                $existing = $this->findExisting($source, $event);

                if ($existing !== null) {
                    return $existing;
                }

                $prepared = $this->prepareLines($lines);

                $entry = JournalEntry::create([
                    'entry_no' => app(OrderNumberService::class)->nextForFinancialYear('JE', $entryDate),
                    'entry_date' => $entryDate->toDateString(),
                    'event' => $event,
                    'source_type' => $source->getMorphClass(),
                    'source_id' => $source->getKey(),
                    'memo' => $memo,
                    'posted_at' => now(),
                    'created_by' => $actorId ?? auth()->id(),
                ]);

                foreach ($prepared as $line) {
                    $entry->lines()->create($line);
                }

                return $entry;
            });
        } catch (QueryException $e) {
            // A concurrent post won the unique (source_type, source_id, event)
            // index. Re-read outside the failed transaction: inside it the
            // snapshot may predate the winner's commit.
            if ($this->isUniqueViolation($e)) {
                $existing = $this->findExisting($source, $event);

                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    /**
     * Post the mirror image of an entry, leaving the original untouched.
     *
     * Idempotent per original entry: the reversal event is
     * "reversal_of_{id}", so reversing twice returns the same reversal entry.
     * Debits and credits are swapped, descriptions preserved, the entry is
     * dated today and the memo carries the reason.
     */
    public function reverse(JournalEntry $entry, string $reason, ?int $actorId = null): JournalEntry
    {
        $source = $entry->source;

        if ($source === null) {
            throw new InvalidArgumentException("Journal entry [{$entry->entry_no}] has no source document to reverse.");
        }

        $lines = $entry->lines()
            ->with('account')
            ->get()
            ->map(fn (JournalLine $line): array => [
                'account' => $line->account->code,
                'debit' => (float) $line->credit,
                'credit' => (float) $line->debit,
                'description' => $line->description,
            ])
            ->all();

        return $this->post('reversal_of_'.$entry->id, $source, now(), $lines, $reason, $actorId);
    }

    /**
     * Debit/credit totals around and inside a date range.
     *
     * Opening is every line of an entry dated before $from, period is
     * $from..$to inclusive, closing is their sum. Two aggregate queries in
     * total (one per range), never one per account.
     *
     * @return array{
     *     opening_debit: float,
     *     opening_credit: float,
     *     period_debit: float,
     *     period_credit: float,
     *     closing_debit: float,
     *     closing_credit: float,
     *     balanced: bool
     * }
     */
    public function trialBalanceBetween(CarbonInterface $from, CarbonInterface $to): array
    {
        $opening = $this->lineTotalsBefore($from->toDateString());
        $period = $this->lineTotalsBetween($from->toDateString(), $to->toDateString());

        $closingDebit = $opening['debit'] + $period['debit'];
        $closingCredit = $opening['credit'] + $period['credit'];

        return [
            'opening_debit' => $opening['debit'],
            'opening_credit' => $opening['credit'],
            'period_debit' => $period['debit'],
            'period_credit' => $period['credit'],
            'closing_debit' => $closingDebit,
            'closing_credit' => $closingCredit,
            'balanced' => abs($period['debit'] - $period['credit']) < 0.005
                && abs($closingDebit - $closingCredit) < 0.005,
        ];
    }

    /**
     * Sum of line debits and credits for entries dated before the day.
     *
     * @return array{debit: float, credit: float}
     */
    private function lineTotalsBefore(string $day): array
    {
        return $this->lineTotals(
            fn ($query) => $query->where('journal_entries.entry_date', '<', $day),
        );
    }

    /**
     * Sum of line debits and credits for entries dated inside the range.
     *
     * @return array{debit: float, credit: float}
     */
    private function lineTotalsBetween(string $from, string $to): array
    {
        return $this->lineTotals(
            fn ($query) => $query->whereBetween('journal_entries.entry_date', [$from, $to]),
        );
    }

    /**
     * One aggregate over journal lines joined to their entries.
     *
     * Joining entries means each line is counted once by its own entry date;
     * no entry is multiplied by the number of its lines.
     *
     * @param  callable(Builder<JournalLine>): void  $constrain
     * @return array{debit: float, credit: float}
     */
    private function lineTotals(callable $constrain): array
    {
        $query = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->selectRaw('COALESCE(SUM(journal_lines.debit), 0) as debit_total, COALESCE(SUM(journal_lines.credit), 0) as credit_total');

        $constrain($query);

        $totals = $query->first();

        return [
            'debit' => (float) ($totals->debit_total ?? 0),
            'credit' => (float) ($totals->credit_total ?? 0),
        ];
    }

    /**
     * Validate and normalize the posted lines.
     *
     * @param  array<int, array{account: string, debit?: int|float|string, credit?: int|float|string, description?: ?string}>  $lines
     * @return array<int, array{ledger_account_id: int, debit: float, credit: float, description: ?string}>
     */
    private function prepareLines(array $lines): array
    {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('A journal entry needs at least two lines.');
        }

        $codes = array_map(
            fn (array $line): string => (string) ($line['account'] ?? ''),
            $lines,
        );

        $accountIds = LedgerAccount::query()
            ->whereIn('code', $codes)
            ->pluck('id', 'code');

        $prepared = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach (array_values($lines) as $index => $line) {
            $position = $index + 1;
            $code = (string) ($line['account'] ?? '');

            $accountId = $accountIds[$code] ?? null;

            if ($accountId === null) {
                throw new InvalidArgumentException("Unknown ledger account code [{$code}] on line {$position}.");
            }

            $debit = $line['debit'] ?? 0;
            $credit = $line['credit'] ?? 0;

            if (! is_numeric($debit) || ! is_numeric($credit)) {
                throw new InvalidArgumentException("Debit and credit must be numeric on line {$position}.");
            }

            if ((float) $debit < 0 || (float) $credit < 0) {
                throw new InvalidArgumentException("Debit and credit must not be negative on line {$position}.");
            }

            $debit = round((float) $debit, 2);
            $credit = round((float) $credit, 2);

            // Checked after rounding so a stored line always carries exactly
            // one positive side and can itself be reversed later.
            if (($debit > 0.0) === ($credit > 0.0)) {
                throw new InvalidArgumentException("Each line must have exactly one of debit or credit greater than zero (line {$position}).");
            }

            $prepared[] = [
                'ledger_account_id' => (int) $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'description' => $line['description'] ?? null,
            ];

            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        if (abs($totalDebit - $totalCredit) > 0.005) {
            throw new InvalidArgumentException(sprintf(
                'Journal entry is not balanced: total debit %.2f vs total credit %.2f.',
                $totalDebit,
                $totalCredit,
            ));
        }

        return $prepared;
    }

    private function findExisting(Model $source, string $event): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('event', $event)
            ->first();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? $e->getCode();

        return $sqlState === '23000'
            || $sqlState === '23505'
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }
}
