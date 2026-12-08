<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\HostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Paying off a non-payment suspension must bring the service back, while an
 * admin's own suspension and a customer who still owes stay untouched.
 */
final class UnsuspendOnPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_paying_the_last_unpaid_invoice_unsuspends_the_service(): void
    {
        $customer = $this->customer();
        $account = $this->suspendedAccount($customer, 'Unpaid invoice INV-1 (due 2026-12-01)');
        $invoice = $this->invoice($customer, 100.00);

        app(BillingService::class)->recordPayment($invoice->id, 100.00, 'bank_transfer');

        $this->assertSame(HostingService::STATUS_ACTIVE, $account->fresh()->status);
        $this->assertNull($account->fresh()->suspended_reason);
    }

    public function test_another_unpaid_invoice_keeps_the_service_suspended(): void
    {
        $customer = $this->customer();
        $account = $this->suspendedAccount($customer, 'Unpaid invoice INV-1 (due 2026-12-01)');
        $invoice = $this->invoice($customer, 100.00);
        $this->invoice($customer, 50.00, Invoice::STATUS_OVERDUE);

        app(BillingService::class)->recordPayment($invoice->id, 100.00, 'bank_transfer');

        $this->assertSame(HostingService::STATUS_SUSPENDED, $account->fresh()->status);
    }

    public function test_an_admin_suspension_is_not_lifted_by_a_payment(): void
    {
        $customer = $this->customer();
        $account = $this->suspendedAccount($customer, 'Suspended by admin: abuse');
        $invoice = $this->invoice($customer, 100.00);

        app(BillingService::class)->recordPayment($invoice->id, 100.00, 'bank_transfer');

        $this->assertSame(HostingService::STATUS_SUSPENDED, $account->fresh()->status);
    }

    private function customer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
    }

    private function suspendedAccount(Customer $customer, string $reason): HostingAccount
    {
        $product = Product::create(['name' => 'Suspended Plan', 'price' => 100]);

        return HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'host_domain' => 'suspended.example.test',
            'status' => HostingService::STATUS_SUSPENDED,
            'suspended_reason' => $reason,
            'suspended_at' => now(),
        ]);
    }

    private function invoice(Customer $customer, float $total, string $status = Invoice::STATUS_SENT): Invoice
    {
        return Invoice::create([
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-UNSUSPEND-'.random_int(1000, 9999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => $status,
            'due_date' => now()->subDays(2),
        ]);
    }
}
