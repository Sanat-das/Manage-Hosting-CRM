<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Applying an issued debit note (billing slice 6b-iii).
 *
 * The note settles as a supplementary invoice that amends the original, and
 * the debit-note journal debits the receivable against revenue and GST. The
 * original invoice is never changed.
 */
final class BillingAdjustmentDebitTest extends TestCase
{
    use RefreshDatabase;

    private BillingAdjustmentService $adjustments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adjustments = app(BillingAdjustmentService::class);
    }

    public function test_applying_a_debit_note_creates_a_linked_supplementary_invoice(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);
        $note = $this->issuedDebitNote($original, 500);

        $applied = $this->adjustments->applyDebitNote($note);

        $this->assertSame(BillingAdjustment::STATUS_APPLIED, $applied->status);
        $this->assertNotNull($applied->applied_at);
        $this->assertNotNull($applied->linked_invoice_id);

        $supplementary = Invoice::findOrFail($applied->linked_invoice_id);

        $this->assertSame(Invoice::STATUS_SENT, $supplementary->status);
        $this->assertSame($customer->id, $supplementary->customer_id);
        $this->assertEqualsWithDelta((float) $note->total, (float) $supplementary->total, 0.001);

        $this->assertCount(1, $supplementary->items);
        $line = $supplementary->items->first();

        $this->assertSame('Debit note line', $line->description);
        $this->assertSame(2, (int) $line->quantity);
        $this->assertEqualsWithDelta(250.0, (float) $line->unit_price, 0.001);
        $this->assertSame('998314', $line->hsn_sac_code);
    }

    public function test_the_supplementary_invoice_amends_the_original_and_has_no_order(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);
        $note = $this->issuedDebitNote($original, 500);

        $applied = $this->adjustments->applyDebitNote($note);
        $supplementary = Invoice::findOrFail($applied->linked_invoice_id);

        $this->assertSame($original->id, $supplementary->amendment_of_invoice_id);
        $this->assertNull($supplementary->order_id);
    }

    public function test_the_original_invoice_is_untouched(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);
        $original->items()->create([
            'description' => 'Hosting - October',
            'quantity' => 1,
            'unit_price' => 1000.0,
            'total' => 1000.0,
        ]);

        $before = [
            'total' => (float) $original->total,
            'paid_amount' => (float) $original->paid_amount,
            'status' => $original->status,
            'items' => $original->items()->count(),
        ];

        $this->adjustments->applyDebitNote($this->issuedDebitNote($original, 500));

        $original->refresh();

        $this->assertSame($before['total'], (float) $original->total);
        $this->assertSame($before['paid_amount'], (float) $original->paid_amount);
        $this->assertSame($before['status'], $original->status);
        $this->assertSame($before['items'], $original->items()->count());
    }

    public function test_the_debit_note_journal_debits_receivable_and_credits_revenue_and_gst(): void
    {
        $this->enableGst();

        $customer = $this->customer('27');
        $original = $this->invoice($customer->id, 2000, ['place_of_supply_code' => '27']);
        $note = $this->issuedDebitNote($original, 1000);

        $this->assertSame(1000.0, (float) $note->subtotal);
        $this->assertSame(90.0, (float) $note->cgst_amount);
        $this->assertSame(90.0, (float) $note->sgst_amount);
        $this->assertSame(1180.0, (float) $note->total);

        $this->adjustments->applyDebitNote($note);

        $entry = $this->journalEntryFor($note, 'debit_note_applied');
        $lines = $this->postedLines($entry);

        $this->assertEqualsWithDelta(1180.0, $lines['1100']['debit'], 0.001);
        $this->assertEqualsWithDelta(1000.0, $lines['4000']['credit'], 0.001);
        $this->assertEqualsWithDelta(90.0, $lines['2100']['credit'], 0.001);
        $this->assertEqualsWithDelta(90.0, $lines['2110']['credit'], 0.001);
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001);
    }

    public function test_applying_the_same_debit_note_twice_is_rejected_and_creates_no_second_invoice(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);
        $note = $this->issuedDebitNote($original, 500);

        $this->adjustments->applyDebitNote($note);

        $invoices = Invoice::count();
        $entries = JournalEntry::count();

        $this->assertValidationError('status', fn () => $this->adjustments->applyDebitNote($note->fresh()));

        $this->assertSame($invoices, Invoice::count());
        $this->assertSame($entries, JournalEntry::count());
    }

    public function test_a_draft_debit_note_cannot_be_applied(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);

        $note = $this->adjustments->create($original, BillingAdjustment::TYPE_DEBIT, [], [
            ['description' => 'Extra charge', 'quantity' => 1, 'unit_price' => 300],
        ]);

        $invoices = Invoice::count();

        $this->assertValidationError('status', fn () => $this->adjustments->applyDebitNote($note));

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->fresh()->status);
        $this->assertSame($invoices, Invoice::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_an_inter_state_debit_note_posts_igst(): void
    {
        $this->enableGst();

        // The customer is in Maharashtra (27), the invoice documents Karnataka
        // (29): the note, and the supplementary invoice, must carry IGST.
        $customer = $this->customer('27');
        $original = $this->invoice($customer->id, 2000, ['place_of_supply_code' => '29']);
        $note = $this->issuedDebitNote($original, 1000);

        $this->assertSame(180.0, (float) $note->igst_amount);

        $this->adjustments->applyDebitNote($note);

        $entry = $this->journalEntryFor($note, 'debit_note_applied');
        $lines = $this->postedLines($entry);

        $this->assertEqualsWithDelta(180.0, $lines['2120']['credit'], 0.001);
        $this->assertArrayNotHasKey('2100', $lines);
        $this->assertArrayNotHasKey('2110', $lines);

        $supplementary = Invoice::findOrFail($note->fresh()->linked_invoice_id);

        $this->assertEqualsWithDelta(180.0, (float) $supplementary->igst_amount, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $supplementary->cgst_amount, 0.001);
    }

    public function test_the_supplementary_invoice_is_billable_with_a_due_date(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);

        $applied = $this->adjustments->applyDebitNote($this->issuedDebitNote($original, 500));
        $supplementary = Invoice::findOrFail($applied->linked_invoice_id);

        $this->assertSame(Invoice::STATUS_SENT, $supplementary->status);
        $this->assertNotNull($supplementary->invoice_no);
        $this->assertNotNull($supplementary->due_date);
        $this->assertTrue($supplementary->due_date->isFuture());
    }

    public function test_a_debit_note_cannot_be_applied_to_a_terminal_invoice(): void
    {
        $customer = $this->customer();
        $original = $this->invoice($customer->id, 1000);
        $note = $this->issuedDebitNote($original, 500);

        // The note was issued while the invoice was live; the invoice then
        // reached a terminal state before the note was applied.
        $original->update(['status' => Invoice::STATUS_VOID]);

        $invoices = Invoice::count();

        $this->assertValidationError('invoice', fn () => $this->adjustments->applyDebitNote($note));

        $this->assertSame($invoices, Invoice::count());
        $this->assertSame(BillingAdjustment::STATUS_ISSUED, $note->fresh()->status);
        $this->assertNull($note->fresh()->linked_invoice_id);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_supplementary_invoice_keeps_the_notes_frozen_gst_when_settings_change(): void
    {
        $this->enableGst();

        $customer = $this->customer('27');
        $original = $this->invoice($customer->id, 2000, ['place_of_supply_code' => '27']);
        $note = $this->issuedDebitNote($original, 1000);

        $frozen = [
            'subtotal' => (float) $note->subtotal,
            'tax' => (float) $note->tax,
            'total' => (float) $note->total,
            'cgst_amount' => (float) $note->cgst_amount,
            'sgst_amount' => (float) $note->sgst_amount,
            'igst_amount' => (float) $note->igst_amount,
        ];

        $this->assertGreaterThan(0.0, $frozen['tax']);

        // Settings changed after the note was issued: applying it must state
        // the note's frozen tax, never recompute it with the new rates.
        GstSetting::query()->update([
            'enabled' => false,
            'cgst_rate' => 2.50,
            'sgst_rate' => 2.50,
            'igst_rate' => 5.00,
        ]);

        $this->adjustments->applyDebitNote($note);

        $supplementary = Invoice::findOrFail($note->fresh()->linked_invoice_id);

        $this->assertEqualsWithDelta($frozen['subtotal'], (float) $supplementary->amount, 0.001);
        $this->assertEqualsWithDelta($frozen['tax'], (float) $supplementary->tax, 0.001);
        $this->assertEqualsWithDelta($frozen['total'], (float) $supplementary->total, 0.001);
        $this->assertEqualsWithDelta($frozen['cgst_amount'], (float) $supplementary->cgst_amount, 0.001);
        $this->assertEqualsWithDelta($frozen['sgst_amount'], (float) $supplementary->sgst_amount, 0.001);
        $this->assertEqualsWithDelta($frozen['igst_amount'], (float) $supplementary->igst_amount, 0.001);
        $this->assertTrue((bool) $supplementary->gst_enabled);

        $noteLine = $note->items->first();
        $line = $supplementary->items->first();

        $this->assertEqualsWithDelta((float) $noteLine->total, (float) $line->total, 0.001);
        $this->assertEqualsWithDelta((float) $noteLine->cgst_amount, (float) $line->cgst_amount, 0.001);
        $this->assertEqualsWithDelta((float) $noteLine->sgst_amount, (float) $line->sgst_amount, 0.001);
        $this->assertNull($line->product_id);
        $this->assertNull($line->order_item_id);

        $entry = $this->journalEntryFor($note, 'debit_note_applied');
        $lines = $this->postedLines($entry);

        $this->assertEqualsWithDelta((float) $supplementary->total, $lines['1100']['debit'], 0.001);
    }

    private function customer(string $stateCode = '27'): Customer
    {
        $user = User::factory()->create();

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Acme Hosting',
            'state_code' => $stateCode,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(int $customerId, float $total, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-DEBIT-'.random_int(10000, 99999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ], $overrides));
    }

    /**
     * Create a debit note through the service and issue it, so it carries a
     * document number and can be applied.
     */
    private function issuedDebitNote(Invoice $invoice, float $amount): BillingAdjustment
    {
        $note = $this->adjustments->create($invoice, BillingAdjustment::TYPE_DEBIT, [
            'adjustment_date' => '2026-05-10',
        ], [
            [
                'description' => 'Debit note line',
                'quantity' => 2,
                'unit_price' => $amount / 2,
                'hsn_sac_code' => '998314',
            ],
        ]);

        return $this->adjustments->issue($note);
    }

    private function enableGst(): void
    {
        GstSetting::firstOrNew([])->fill([
            'legal_name' => 'Acme Hosting Pvt Ltd',
            'state_code' => '27',
            'state_name' => 'Maharashtra',
            'cgst_rate' => 9.00,
            'sgst_rate' => 9.00,
            'igst_rate' => 18.00,
            'enabled' => true,
            'tax_mode' => 'global',
        ])->save();
    }

    private function journalEntryFor(Model $source, string $event): JournalEntry
    {
        return JournalEntry::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('event', $event)
            ->sole();
    }

    /**
     * The entry's debits and credits summed per account code.
     *
     * @return array<string, array{debit: float, credit: float}>
     */
    private function postedLines(JournalEntry $entry): array
    {
        $entry->load('lines.account');

        $posted = [];

        foreach ($entry->lines as $line) {
            $code = (string) $line->account->code;
            $posted[$code] ??= ['debit' => 0.0, 'credit' => 0.0];

            $posted[$code]['debit'] = round($posted[$code]['debit'] + (float) $line->debit, 2);
            $posted[$code]['credit'] = round($posted[$code]['credit'] + (float) $line->credit, 2);
        }

        return $posted;
    }

    private function assertValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail("Expected a ValidationException for [{$key}].");
    }
}
