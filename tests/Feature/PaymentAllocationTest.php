<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Every rupee of a completed payment is traceably applied to an invoice, or
 * left unallocated when it was credited as an overpayment.
 *
 * The allocation ledger must mirror the existing money behaviour exactly:
 * paid_amount, invoice status and the customer's wallet credit are unchanged
 * by it.
 */
final class PaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_partial_payment_creates_an_allocation_for_the_amount_applied(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 400.00, 'bank_transfer');

        $allocation = PaymentAllocation::sole();

        $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $allocation->status);
        $this->assertSame($invoice->id, (int) $allocation->invoice_id);
        $this->assertEqualsWithDelta(400.0, (float) $allocation->amount, 0.001);

        $this->assertEqualsWithDelta(400.0, app(PaymentAllocationService::class)->appliedTo($invoice), 0.001);
        $this->assertEqualsWithDelta(400.0, (float) $invoice->fresh()->paid_amount, 0.001);
    }

    public function test_an_overpayment_allocates_only_the_outstanding_balance(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);

        $service = app(BillingService::class);
        $service->recordPayment($invoice->id, 400.00, 'bank_transfer');
        $result = $service->recordPayment($invoice->id, 700.00, 'bank_transfer');

        $this->assertSame('overpaid', $result['status']);

        $allocations = PaymentAllocation::orderBy('id')->get();

        $this->assertCount(2, $allocations);
        $this->assertEqualsWithDelta(400.0, (float) $allocations[0]->amount, 0.001);
        $this->assertEqualsWithDelta(600.0, (float) $allocations[1]->amount, 0.001);

        $allocationsService = app(PaymentAllocationService::class);

        $this->assertEqualsWithDelta(1000.0, $allocationsService->appliedTo($invoice->fresh()), 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $invoice->fresh()->paid_amount, 0.001);

        // The excess is a wallet credit, not an allocation.
        $this->assertEqualsWithDelta(100.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertEqualsWithDelta(100.0, $allocationsService->unallocated(Payment::findOrFail($result['payment_id'])), 0.001);
    }

    public function test_a_wallet_payment_allocates_the_applied_amount_and_debits_the_credit(): void
    {
        $customer = $this->customer(500.00);
        $invoice = $this->invoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 300.00, 'wallet');

        $this->assertEqualsWithDelta(200.0, (float) $customer->fresh()->credit, 0.001);

        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'type' => 'debit',
            'balance_type' => 'credit',
            'amount' => 300.00,
        ]);

        $this->assertEqualsWithDelta(300.0, app(PaymentAllocationService::class)->appliedTo($invoice->fresh()), 0.001);
    }

    public function test_a_refused_wallet_payment_leaves_no_allocation_and_no_payment(): void
    {
        $customer = $this->customer(10.00);
        $invoice = $this->invoice($customer, 100.00);

        try {
            app(BillingService::class)->recordPayment($invoice->id, 50.00, 'wallet');
            $this->fail('A wallet payment beyond the credit must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(Invoice::STATUS_SENT, $invoice->fresh()->status);
    }

    public function test_allocating_more_than_the_payment_amount_throws_and_inserts_nothing(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);
        $payment = $this->completedPayment($invoice, 100.00);

        try {
            app(PaymentAllocationService::class)->allocate($payment, $invoice, 150.00);
            $this->fail('An allocation beyond the payment amount must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('payment', strtolower($e->getMessage()));
        }

        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_reversing_an_allocation_keeps_the_row_and_frees_the_amount(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);
        $payment = $this->completedPayment($invoice, 400.00);

        $service = app(PaymentAllocationService::class);
        $allocation = $service->allocate($payment, $invoice, 400.00);

        $this->assertEqualsWithDelta(400.0, $service->appliedTo($invoice), 0.001);

        $reversed = $service->reverse($allocation, 'Payment refunded');

        $this->assertSame($allocation->id, $reversed->id);
        $this->assertSame(PaymentAllocation::STATUS_REVERSED, $reversed->status);
        $this->assertSame('Payment refunded', $reversed->reversal_reason);
        $this->assertNotNull($reversed->reversed_at);
        $this->assertEqualsWithDelta(400.0, (float) $reversed->amount, 0.001);

        // The row is kept, never deleted.
        $this->assertSame(1, PaymentAllocation::count());
        $this->assertDatabaseHas('payment_allocations', [
            'id' => $allocation->id,
            'status' => PaymentAllocation::STATUS_REVERSED,
            'reversal_reason' => 'Payment refunded',
        ]);

        $this->assertEqualsWithDelta(0.0, $service->appliedTo($invoice), 0.001);
    }

    public function test_each_completed_payment_on_an_invoice_gets_its_own_allocation(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);

        $service = app(BillingService::class);
        $service->recordPayment($invoice->id, 300.00, 'bank_transfer');
        $service->recordPayment($invoice->id, 200.00, 'bank_transfer');

        $allocations = PaymentAllocation::orderBy('id')->get();

        $this->assertCount(2, $allocations);
        $this->assertNotSame((int) $allocations[0]->payment_id, (int) $allocations[1]->payment_id);
        $this->assertEqualsWithDelta(300.0, (float) $allocations[0]->amount, 0.001);
        $this->assertEqualsWithDelta(200.0, (float) $allocations[1]->amount, 0.001);
        $this->assertEqualsWithDelta(500.0, app(PaymentAllocationService::class)->appliedTo($invoice->fresh()), 0.001);
    }

    public function test_mark_paid_allocates_the_amount_the_invoice_could_use(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000.00);

        $service = app(BillingService::class);
        $service->markPaid($invoice->id, 400.00, 'bank_transfer');
        $service->markPaid($invoice->id, 700.00, 'bank_transfer');

        $allocations = PaymentAllocation::orderBy('id')->get();

        $this->assertCount(2, $allocations);
        $this->assertEqualsWithDelta(400.0, (float) $allocations[0]->amount, 0.001);
        $this->assertEqualsWithDelta(600.0, (float) $allocations[1]->amount, 0.001);
        $this->assertEqualsWithDelta(1000.0, app(PaymentAllocationService::class)->appliedTo($invoice->fresh()), 0.001);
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
            'invoice_no' => 'INV-ALLOC-'.Str::upper(Str::random(8)),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ]);
    }

    private function completedPayment(Invoice $invoice, float $amount): Payment
    {
        return Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'method' => 'bank_transfer',
            'status' => 'completed',
        ]);
    }
}
