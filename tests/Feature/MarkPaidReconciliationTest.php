<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * markPaid() reconciles the invoice with the money it actually received: the
 * paid_amount column is clamped to the invoice total, the excess becomes
 * customer credit with its wallet row, and the payment journal states the
 * applied part and the excess separately.
 */
final class MarkPaidReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_overpaying_payments_clamp_paid_amount_and_credit_the_excess(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);

        $service = app(BillingService::class);
        $service->markPaid($invoice->id, 600.00, 'bank_transfer');
        $service->markPaid($invoice->id, 600.00, 'bank_transfer');

        $invoice->refresh();

        // 1200 was received for a 1000 invoice: the column never exceeds the total.
        $this->assertEqualsWithDelta(1000.0, (float) $invoice->paid_amount, 0.001);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);

        $this->assertEqualsWithDelta(200.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(1, CustomerWallet::where('invoice_id', $invoice->id)->count());
        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'type' => 'credit',
            'balance_type' => 'credit',
            'amount' => 200.00,
            'description' => 'Overpayment credit on invoice '.$invoice->invoice_no,
        ]);

        // The first payment settled 600; the second settled the last 400 and
        // left 200 as credit, so 1300 is credited only with the excess.
        $this->assertEqualsWithDelta(200.0, $this->creditedTo('1300'), 0.001);
        $this->assertEqualsWithDelta(200.0, $this->paymentJournalCredits('1300'), 0.001);
    }

    public function test_a_single_partial_mark_paid_leaves_the_balance_due_and_a_balanced_entry(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);

        app(BillingService::class)->markPaid($invoice->id, 600.00, 'bank_transfer');

        $invoice->refresh();

        $this->assertEqualsWithDelta(600.0, (float) $invoice->paid_amount, 0.001);
        // The legacy method leaves a short invoice partial, never paid.
        $this->assertSame(Invoice::STATUS_PARTIAL, $invoice->status);
        $this->assertNull($invoice->paid_at);
        $this->assertEqualsWithDelta(400.0, $invoice->dueAmount(), 0.001);

        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(0, CustomerWallet::count());

        $entry = JournalEntry::sole();

        $this->assertEqualsWithDelta((float) $entry->lines()->sum('debit'), (float) $entry->lines()->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(600.0, $this->entryAccount($entry, '1200', 'debit'), 0.001);
        $this->assertEqualsWithDelta(600.0, $this->entryAccount($entry, '1100', 'credit'), 0.001);
        $this->assertSame(0.0, $this->entryAccount($entry, '1300', 'credit'));
    }

    private function customer(float $credit = 0.0): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
            'credit' => $credit,
        ]);
    }

    private function invoice(Customer $customer, float $total): Invoice
    {
        return Invoice::create([
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-MARKPAID-'.random_int(10000, 99999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ]);
    }

    /**
     * Every credit posted to an account code, across all journal entries.
     */
    private function creditedTo(string $accountCode): float
    {
        return (float) JournalLine::query()
            ->whereHas('account', fn ($query) => $query->where('code', $accountCode))
            ->sum('credit');
    }

    /**
     * The credit an account received from payment journals only.
     */
    private function paymentJournalCredits(string $accountCode): float
    {
        return (float) JournalLine::query()
            ->whereHas('entry', fn ($query) => $query->where('event', 'payment_recorded'))
            ->whereHas('account', fn ($query) => $query->where('code', $accountCode))
            ->sum('credit');
    }

    private function entryAccount(JournalEntry $entry, string $accountCode, string $side): float
    {
        return (float) $entry->lines()
            ->whereHas('account', fn ($query) => $query->where('code', $accountCode))
            ->sum($side);
    }
}
