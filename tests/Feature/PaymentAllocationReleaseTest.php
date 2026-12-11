<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\Billing\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Releasing allocations when an invoice total shrinks: the ledger is corrected
 * by reversal plus reallocation, never by deleting or mutating rows.
 */
final class PaymentAllocationReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_reverses_the_row_and_reallocates_the_remainder(): void
    {
        $invoice = $this->invoice($this->customer(), 1000.00);
        $payment = $this->completedPayment($invoice, 600.00);

        $service = app(PaymentAllocationService::class);
        $service->allocate($payment, $invoice, 600.00);

        $released = $service->release($invoice, 200.00, 'Invoice total reduced');

        $this->assertEqualsWithDelta(200.0, $released, 0.001);
        $this->assertEqualsWithDelta(400.0, $service->appliedTo($invoice), 0.001);

        $this->assertSame(1, PaymentAllocation::where('status', PaymentAllocation::STATUS_REVERSED)->count());
        $this->assertSame(1, PaymentAllocation::where('status', PaymentAllocation::STATUS_ACTIVE)->count());

        $reversed = PaymentAllocation::where('status', PaymentAllocation::STATUS_REVERSED)->sole();
        $this->assertEqualsWithDelta(600.0, (float) $reversed->amount, 0.001);
        $this->assertSame($invoice->id, (int) $reversed->invoice_id);

        $active = PaymentAllocation::where('status', PaymentAllocation::STATUS_ACTIVE)->sole();
        $this->assertEqualsWithDelta(400.0, (float) $active->amount, 0.001);

        // The payment row is untouched: no second payment, same amount.
        $this->assertSame(1, Payment::count());
        $this->assertEqualsWithDelta(600.0, (float) $payment->fresh()->amount, 0.001);
    }

    public function test_releasing_more_than_applied_releases_everything(): void
    {
        $invoice = $this->invoice($this->customer(), 1000.00);
        $payment = $this->completedPayment($invoice, 600.00);

        $service = app(PaymentAllocationService::class);
        $service->allocate($payment, $invoice, 600.00);

        $released = $service->release($invoice, 900.00, 'Invoice voided');

        $this->assertEqualsWithDelta(600.0, $released, 0.001);
        $this->assertEqualsWithDelta(0.0, $service->appliedTo($invoice), 0.001);
        $this->assertSame(0, PaymentAllocation::where('status', PaymentAllocation::STATUS_ACTIVE)->count());
        $this->assertSame(1, PaymentAllocation::where('status', PaymentAllocation::STATUS_REVERSED)->count());
    }

    public function test_the_newest_allocation_is_released_first(): void
    {
        $invoice = $this->invoice($this->customer(), 1000.00);
        $olderPayment = $this->completedPayment($invoice, 300.00);
        $newerPayment = $this->completedPayment($invoice, 200.00);

        $service = app(PaymentAllocationService::class);
        $older = $service->allocate($olderPayment, $invoice, 300.00);
        $newer = $service->allocate($newerPayment, $invoice, 200.00);

        $released = $service->release($invoice, 200.00, 'Invoice total reduced');

        $this->assertEqualsWithDelta(200.0, $released, 0.001);
        $this->assertEqualsWithDelta(300.0, $service->appliedTo($invoice), 0.001);

        $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $older->fresh()->status);
        $this->assertSame(PaymentAllocation::STATUS_REVERSED, $newer->fresh()->status);
    }

    public function test_a_release_of_zero_writes_nothing(): void
    {
        $invoice = $this->invoice($this->customer(), 1000.00);
        $payment = $this->completedPayment($invoice, 300.00);

        $service = app(PaymentAllocationService::class);
        $allocation = $service->allocate($payment, $invoice, 300.00);

        $released = $service->release($invoice, 0.0, 'Invoice total reduced');

        $this->assertSame(0.0, $released);
        $this->assertSame(1, PaymentAllocation::count());
        $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $allocation->fresh()->status);
        $this->assertNull($allocation->fresh()->reversed_at);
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
            'invoice_no' => 'INV-REL-'.Str::upper(Str::random(8)),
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
