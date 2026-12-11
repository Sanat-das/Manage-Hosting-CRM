<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\Billing\JournalPostingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Journal slice 6a: the double-entry posting service.
 *
 * Covers balanced posting with linked accounts, every rejection path
 * (unbalanced, one-sided lines, unknown account, zero/negative, too few
 * lines), idempotency per source and event, financial-year entry numbering
 * and the reversal primitive.
 */
class JournalPostingTest extends TestCase
{
    use RefreshDatabase;

    private JournalPostingService $journal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->journal = app(JournalPostingService::class);
    }

    public function test_a_balanced_entry_posts_with_its_lines_linked_to_the_accounts(): void
    {
        $source = $this->makeCustomer();

        $entry = $this->journal->post('invoice_raised', $source, Carbon::parse('2026-05-10'), [
            ['account' => '1100', 'debit' => 1180, 'credit' => 0, 'description' => 'Invoice total'],
            ['account' => '4000', 'debit' => 0, 'credit' => 1000, 'description' => 'Service'],
            ['account' => '2100', 'debit' => 0, 'credit' => 90],
            ['account' => '2110', 'debit' => 0, 'credit' => 90],
        ]);

        $this->assertSame('invoice_raised', $entry->event);
        $this->assertSame('2026-05-10', $entry->entry_date->toDateString());
        $this->assertNotNull($entry->posted_at);
        $this->assertSame($source->getMorphClass(), $entry->source_type);
        $this->assertSame($source->id, $entry->source_id);
        $this->assertTrue($entry->source->is($source));
        $this->assertDatabaseHas('journal_entries', [
            'id' => $entry->id,
            'entry_no' => $entry->entry_no,
            'event' => 'invoice_raised',
        ]);

        $entry->load('lines.account');
        $linesByCode = $entry->lines->keyBy(fn (JournalLine $line) => $line->account->code);

        $this->assertCount(4, $linesByCode);
        $this->assertSame($entry->id, $linesByCode['1100']->journal_entry_id);
        $this->assertEquals(1180.0, (float) $linesByCode['1100']->debit);
        $this->assertEquals(1000.0, (float) $linesByCode['4000']->credit);
        $this->assertEquals(90.0, (float) $linesByCode['2100']->credit);
        $this->assertEquals(90.0, (float) $linesByCode['2110']->credit);
        $this->assertSame('Invoice total', $linesByCode['1100']->description);
        $this->assertEquals(1180.0, (float) $entry->lines->sum('debit'));
        $this->assertEquals(1180.0, (float) $entry->lines->sum('credit'));
    }

    public function test_unbalanced_lines_are_rejected_and_nothing_is_written(): void
    {
        try {
            $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-05-10'), [
                ['account' => '1100', 'debit' => 100, 'credit' => 0],
                ['account' => '4000', 'debit' => 0, 'credit' => 90],
            ]);

            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('100.00', $e->getMessage());
            $this->assertStringContainsString('90.00', $e->getMessage());
        }

        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_lines', 0);
    }

    public function test_a_line_with_both_sides_is_rejected(): void
    {
        $this->assertPostRejected([
            ['account' => '1100', 'debit' => 10, 'credit' => 10],
            ['account' => '4000', 'debit' => 0, 'credit' => 10],
        ], 'exactly one of debit or credit');
    }

    public function test_a_line_with_neither_side_is_rejected(): void
    {
        $this->assertPostRejected([
            ['account' => '1100', 'debit' => 0, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 0],
        ], 'exactly one of debit or credit');
    }

    public function test_an_unknown_account_code_is_rejected(): void
    {
        $this->assertPostRejected([
            ['account' => '9999', 'debit' => 10, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 10],
        ], '9999');
    }

    public function test_a_single_line_entry_is_rejected(): void
    {
        $this->assertPostRejected([
            ['account' => '1100', 'debit' => 100, 'credit' => 0],
        ], 'at least two lines');
    }

    public function test_posting_the_same_event_for_the_same_source_twice_returns_the_same_entry(): void
    {
        $source = $this->makeCustomer();
        $lines = [
            ['account' => '1100', 'debit' => 100, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 100],
        ];

        $first = $this->journal->post('invoice_raised', $source, Carbon::parse('2026-05-10'), $lines);
        $second = $this->journal->post('invoice_raised', $source, Carbon::parse('2026-05-11'), $lines);

        $this->assertTrue($first->is($second));
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_lines', 2);
    }

    public function test_different_sources_with_the_same_event_create_different_entries(): void
    {
        $lines = [
            ['account' => '1100', 'debit' => 100, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 100],
        ];

        $first = $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-05-10'), $lines);
        $second = $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-05-10'), $lines);

        $this->assertFalse($first->is($second));
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseCount('journal_lines', 4);
    }

    public function test_entry_numbers_are_financial_year_scoped_and_sequential(): void
    {
        $lines = [
            ['account' => '1100', 'debit' => 100, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 100],
        ];

        $first = $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-05-10'), $lines);
        $second = $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-05-11'), $lines);
        $previousYear = $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-03-31'), $lines);

        $this->assertSame('JE-2627-00001', $first->entry_no);
        $this->assertSame('JE-2627-00002', $second->entry_no);
        $this->assertSame('JE-2526-00001', $previousYear->entry_no);
    }

    public function test_reverse_posts_swapped_lines_and_leaves_the_original_untouched(): void
    {
        Carbon::setTestNow('2026-06-01 12:00:00');

        $source = $this->makeCustomer();

        $original = $this->journal->post('invoice_raised', $source, Carbon::parse('2026-05-10'), [
            ['account' => '1100', 'debit' => 1180, 'credit' => 0, 'description' => 'Receivable'],
            ['account' => '4000', 'debit' => 0, 'credit' => 1000],
            ['account' => '2100', 'debit' => 0, 'credit' => 90],
            ['account' => '2110', 'debit' => 0, 'credit' => 90],
        ], 'Invoice INV-1');

        $reversal = $this->journal->reverse($original, 'Invoice voided', 7);

        $this->assertSame('reversal_of_'.$original->id, $reversal->event);
        $this->assertSame('Invoice voided', $reversal->memo);
        $this->assertSame('2026-06-01', $reversal->entry_date->toDateString());
        $this->assertSame(7, $reversal->created_by);
        $this->assertSame($source->getMorphClass(), $reversal->source_type);
        $this->assertSame($source->id, $reversal->source_id);

        $reversal->load('lines.account');
        $reversedByCode = $reversal->lines->keyBy(fn (JournalLine $line) => $line->account->code);

        $this->assertCount(4, $reversedByCode);
        $this->assertEquals(0.0, (float) $reversedByCode['1100']->debit);
        $this->assertEquals(1180.0, (float) $reversedByCode['1100']->credit);
        $this->assertEquals(1000.0, (float) $reversedByCode['4000']->debit);
        $this->assertEquals(90.0, (float) $reversedByCode['2100']->debit);
        $this->assertEquals(90.0, (float) $reversedByCode['2110']->debit);
        $this->assertSame('Receivable', $reversedByCode['1100']->description);

        $original->refresh()->load('lines.account');
        $originalByCode = $original->lines->keyBy(fn (JournalLine $line) => $line->account->code);

        $this->assertSame('2026-05-10', $original->entry_date->toDateString());
        $this->assertCount(4, $originalByCode);
        $this->assertEquals(1180.0, (float) $originalByCode['1100']->debit);
        $this->assertEquals(0.0, (float) $originalByCode['1100']->credit);

        $again = $this->journal->reverse($original, 'Invoice voided', 7);

        $this->assertTrue($reversal->is($again));
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseCount('journal_lines', 8);
    }

    public function test_zero_and_negative_lines_are_rejected(): void
    {
        $this->assertPostRejected([
            ['account' => '1100', 'debit' => 0, 'credit' => 0],
            ['account' => '4000', 'debit' => 10, 'credit' => 0],
        ], 'exactly one of debit or credit');

        $this->assertPostRejected([
            ['account' => '1100', 'debit' => -10, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 10],
        ], 'negative');
    }

    /**
     * @param  array<int, array{account: string, debit?: int|float, credit?: int|float}>  $lines
     */
    private function assertPostRejected(array $lines, string $messagePart): void
    {
        try {
            $this->journal->post('invoice_raised', $this->makeCustomer(), Carbon::parse('2026-05-10'), $lines);

            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }

        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_lines', 0);
    }

    private function makeCustomer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'company' => 'Journal Test Corp',
            'status' => 'active',
        ]);
    }
}
