<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use App\Services\Billing\BillingService;
use App\Services\Billing\JournalPostingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Applying an issued credit note (billing slice 6b-ii).
 *
 * The note is credited to the wallet in full and the part the invoice can use
 * is spent back from it as a wallet payment, so the receivable drops and only
 * the excess stays as customer credit. The note and payment journals are
 * posted alongside, idempotently.
 */
final class BillingAdjustmentApplyTest extends TestCase
{
    use RefreshDatabase;

    private BillingAdjustmentService $adjustments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adjustments = app(BillingAdjustmentService::class);
    }

    public function test_a_credit_note_reduces_the_invoice_receivable_through_the_wallet(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);
        $note = $this->issuedNote($invoice, 300);

        $applied = $this->adjustments->applyCreditNote($note);

        $this->assertSame(BillingAdjustment::STATUS_APPLIED, $applied->status);
        $this->assertNotNull($applied->applied_at);
        $this->assertSame(300.0, (float) $applied->receivable_reduction);
        $this->assertSame(0.0, (float) $applied->wallet_credit);
        $this->assertNotNull($applied->journal_entry_id);

        $invoice->refresh();

        $this->assertSame(700.0, $invoice->dueAmount());
        $this->assertSame(300.0, (float) $invoice->paid_amount);

        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'method' => 'wallet',
            'amount' => 300,
        ]);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
    }

    public function test_a_credit_note_larger_than_the_due_reduces_the_invoice_to_zero_and_credits_the_excess(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);
        $note = $this->issuedNote($invoice, 1500);

        $applied = $this->adjustments->applyCreditNote($note);

        $this->assertSame(1000.0, (float) $applied->receivable_reduction);
        $this->assertSame(500.0, (float) $applied->wallet_credit);

        $invoice->refresh();

        $this->assertSame(0.0, $invoice->dueAmount());
        $this->assertSame(1000.0, (float) $invoice->paid_amount);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertEqualsWithDelta(500.0, (float) $customer->fresh()->credit, 0.001);
    }

    public function test_a_credit_note_on_a_fully_paid_invoice_credits_the_wallet_without_a_payment(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000, [
            'paid_amount' => 1000,
            'status' => Invoice::STATUS_PAID,
        ]);
        $note = $this->issuedNote($invoice, 300);

        $applied = $this->adjustments->applyCreditNote($note);

        $this->assertSame(0.0, (float) $applied->receivable_reduction);
        $this->assertSame(300.0, (float) $applied->wallet_credit);
        $this->assertNotNull($applied->journal_entry_id);

        $this->assertEqualsWithDelta(300.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(0, Payment::count());
        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'type' => 'credit',
            'balance_type' => 'credit',
            'amount' => 300,
        ]);
    }

    public function test_applying_the_same_note_twice_is_rejected_and_changes_nothing(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);
        $note = $this->issuedNote($invoice, 300);

        $this->adjustments->applyCreditNote($note);

        $entries = JournalEntry::count();
        $payments = Payment::count();

        $this->assertValidationError('status', fn () => $this->adjustments->applyCreditNote($note->fresh()));

        $this->assertSame(300.0, (float) $invoice->fresh()->paid_amount);
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame($payments, Payment::count());
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
    }

    public function test_a_draft_note_cannot_be_applied(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);

        $note = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], [
            ['description' => 'Downtime', 'quantity' => 1, 'unit_price' => 300],
        ]);

        $this->assertValidationError('status', fn () => $this->adjustments->applyCreditNote($note));

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, CustomerWallet::count());
        $this->assertSame(0.0, (float) $invoice->fresh()->paid_amount);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function terminalInvoiceStatuses(): array
    {
        return [
            'void' => [Invoice::STATUS_VOID],
            'cancelled' => [Invoice::STATUS_CANCELLED],
            'refunded' => [Invoice::STATUS_REFUNDED],
        ];
    }

    #[DataProvider('terminalInvoiceStatuses')]
    public function test_a_credit_note_cannot_be_applied_to_a_terminal_invoice(string $status): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);
        $note = $this->issuedNote($invoice, 300);

        // The note was issued while the invoice was live; the invoice then
        // reached a terminal state before the note was applied.
        $invoice->update(['status' => $status]);

        $before = [
            'status' => (string) $invoice->fresh()->status,
            'paid_amount' => (float) $invoice->fresh()->paid_amount,
            'payments' => Payment::count(),
            'wallet' => CustomerWallet::count(),
            'note_status' => (string) $note->fresh()->status,
        ];

        $this->assertValidationError('invoice', fn () => $this->adjustments->applyCreditNote($note));

        $invoice->refresh();

        $this->assertSame($before['status'], $invoice->status);
        $this->assertSame($before['paid_amount'], (float) $invoice->paid_amount);
        $this->assertSame($before['payments'], Payment::count());
        $this->assertSame($before['wallet'], CustomerWallet::count());
        $this->assertSame($before['note_status'], $note->fresh()->status);
        $this->assertSame(0.0, (float) $customer->fresh()->credit);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_credit_note_journal_posts_subtotal_gst_and_the_full_credit(): void
    {
        $this->enableGst();

        $customer = $this->customer('27');
        $invoice = $this->invoice($customer->id, 2000, ['place_of_supply_code' => '27']);
        $note = $this->issuedNote($invoice, 1000);

        $this->assertSame(1000.0, (float) $note->subtotal);
        $this->assertSame(90.0, (float) $note->cgst_amount);
        $this->assertSame(90.0, (float) $note->sgst_amount);
        $this->assertSame(1180.0, (float) $note->total);

        $this->adjustments->applyCreditNote($note);

        $entry = $this->journalEntryFor($note, 'credit_note_applied');
        $lines = $this->postedLines($entry);

        $this->assertEqualsWithDelta(1000.0, $lines['4200']['debit'], 0.001);
        $this->assertEqualsWithDelta(90.0, $lines['2100']['debit'], 0.001);
        $this->assertEqualsWithDelta(90.0, $lines['2110']['debit'], 0.001);
        $this->assertEqualsWithDelta(1180.0, $lines['1300']['credit'], 0.001);
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001);
    }

    public function test_a_cash_payment_journal_debits_cash_and_credits_receivable_and_the_excess(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);

        $result = app(BillingService::class)->recordPayment($invoice->id, 1200, 'cash');
        $payment = Payment::findOrFail($result['payment_id']);

        $entry = $this->journalEntryFor($payment, 'payment_recorded');
        $lines = $this->postedLines($entry);

        $this->assertEqualsWithDelta(1200.0, $lines['1200']['debit'], 0.001);
        $this->assertEqualsWithDelta(1000.0, $lines['1100']['credit'], 0.001);
        $this->assertEqualsWithDelta(200.0, $lines['1300']['credit'], 0.001);
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001);
    }

    public function test_a_wallet_payment_journal_debits_customer_credits_and_credits_receivable(): void
    {
        $customer = $this->customer('27', 500);
        $invoice = $this->invoice($customer->id, 300);

        $result = app(BillingService::class)->recordPayment($invoice->id, 300, 'wallet');
        $payment = Payment::findOrFail($result['payment_id']);

        $entry = $this->journalEntryFor($payment, 'payment_recorded');
        $lines = $this->postedLines($entry);

        $this->assertEqualsWithDelta(300.0, $lines['1300']['debit'], 0.001);
        $this->assertEqualsWithDelta(300.0, $lines['1100']['credit'], 0.001);
        $this->assertArrayNotHasKey('1200', $lines);
    }

    public function test_posting_is_idempotent_and_a_second_apply_does_not_duplicate_entries(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, 1000);
        $note = $this->issuedNote($invoice, 300);

        $this->adjustments->applyCreditNote($note);

        // The note journal and the wallet payment journal.
        $this->assertSame(2, JournalEntry::count());
        $entries = JournalEntry::count();
        $lines = JournalLine::count();

        $this->assertValidationError('status', fn () => $this->adjustments->applyCreditNote($note->fresh()));

        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame($lines, JournalLine::count());

        // Re-posting the same event for the same source returns the entry.
        $entry = $this->journalEntryFor($note, 'credit_note_applied');

        $again = app(JournalPostingService::class)->post('credit_note_applied', $note->fresh(), $note->adjustment_date, [
            ['account' => '4200', 'debit' => 300, 'credit' => 0],
            ['account' => '1300', 'debit' => 0, 'credit' => 300],
        ]);

        $this->assertTrue($entry->is($again));
        $this->assertSame($entries, JournalEntry::count());
    }

    private function customer(string $stateCode = '27', float $credit = 0.0): Customer
    {
        $user = User::factory()->create();

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Acme Hosting',
            'state_code' => $stateCode,
            'status' => 'active',
            'credit' => $credit,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(int $customerId, float $total, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-APPLY-'.random_int(10000, 99999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ], $overrides));
    }

    /**
     * Create a credit note through the service and issue it, so it carries a
     * document number and the journal can reference it.
     */
    private function issuedNote(Invoice $invoice, float $amount): BillingAdjustment
    {
        $note = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [
            'adjustment_date' => '2026-05-10',
        ], [
            ['description' => 'Service credit', 'quantity' => 1, 'unit_price' => $amount],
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
