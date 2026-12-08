<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Wallet credit must be spendable: a wallet payment debits the customer's
 * credit and writes one ledger row, and it is refused when the credit is short.
 */
final class WalletPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_payment_spends_credit(): void
    {
        $customer = $this->customer(100.00);
        $invoice = $this->invoice($customer, 100.00);

        $result = app(BillingService::class)->recordPayment($invoice->id, 100.00, 'wallet');

        $this->assertSame('paid', $result['status']);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);

        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'type' => 'debit',
            'balance_type' => 'credit',
            'amount' => 100.00,
        ]);
    }

    public function test_wallet_payment_without_enough_credit_is_refused(): void
    {
        $customer = $this->customer(10.00);
        $invoice = $this->invoice($customer, 100.00);

        try {
            app(BillingService::class)->recordPayment($invoice->id, 50.00, 'wallet');
            $this->fail('A wallet payment beyond the credit must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertEqualsWithDelta(10.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(Invoice::STATUS_SENT, $invoice->fresh()->status);
        $this->assertSame(0, Payment::count());
    }

    private function customer(float $credit): Customer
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
            'invoice_no' => 'INV-WALLET-'.random_int(1000, 9999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ]);
    }
}
