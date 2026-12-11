<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\InvoicePaid;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceVersionRecorder;
use App\Services\Billing\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The financial details of a paid or partly paid invoice are editable, and
 * the edit is reconciled against the money already recorded: an increase
 * leaves the payments applied and raises the outstanding balance, a decrease
 * releases the excess allocations and credits the customer. Payment rows are
 * never modified, and terminal invoices stay amount-locked.
 */
final class InvoicePaidEditingTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsEditor(): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        foreach (['invoices.view', 'invoices.create', 'invoices.edit'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
            $adminRole->permissions()->syncWithoutDetaching($permission->id);
        }

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function customer(float $credit = 0.0): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'state_code' => '27',
            'status' => 'active',
            'credit' => $credit,
        ]);
    }

    /**
     * An invoice raised through the billing engine, so its lines exist the
     * way the application writes them.
     */
    private function billedInvoice(Customer $customer, float $amount): Invoice
    {
        return app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => $amount,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount],
        ], '27');
    }

    /**
     * Record a payment through the engine, so its allocation exists.
     */
    private function pay(Invoice $invoice, float $amount): void
    {
        app(BillingService::class)->recordPayment($invoice->id, $amount, 'bank_transfer');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(Invoice $invoice, float $unitPrice, array $overrides = []): array
    {
        $line = $invoice->items()->orderBy('id')->firstOrFail();

        return array_merge([
            'status' => $invoice->status,
            'edit_reason' => 'Corrected the invoice amount',
            'items' => [
                ['id' => $line->id, 'description' => $line->description, 'quantity' => 1, 'unit_price' => $unitPrice],
            ],
        ], $overrides);
    }

    public function test_a_partial_invoice_increased_keeps_the_payment_and_raises_the_outstanding_balance(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $paymentAttributes = $payment->getAttributes();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertRedirect();

        $invoice->refresh();

        // The payment row is untouched; only the invoice moved.
        $this->assertSame($paymentAttributes, $payment->fresh()->getAttributes());

        $this->assertSame(800.0, (float) $invoice->total);
        $this->assertSame(600.0, (float) $invoice->paid_amount);
        $this->assertSame(Invoice::STATUS_PARTIAL, $invoice->status);
        $this->assertSame(200.0, $invoice->dueAmount());
        $this->assertSame(0, CustomerWallet::count());
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(600.0, app(PaymentAllocationService::class)->appliedTo($invoice));
    }

    public function test_a_partial_invoice_reduced_below_the_paid_amount_credits_the_customer(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $paymentAttributes = $payment->getAttributes();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 500.00))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(500.0, (float) $invoice->total);
        $this->assertSame(500.0, (float) $invoice->paid_amount);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertSame(0.0, $invoice->dueAmount());
        $this->assertSame(500.0, app(PaymentAllocationService::class)->appliedTo($invoice));
        $this->assertEqualsWithDelta(100.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame($paymentAttributes, $payment->fresh()->getAttributes());

        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'type' => 'credit',
            'balance_type' => 'credit',
            'amount' => 100.00,
        ]);
    }

    public function test_a_partial_invoice_increased_beyond_its_paid_amount_stays_partial(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 1200.00))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(1200.0, (float) $invoice->total);
        $this->assertSame(Invoice::STATUS_PARTIAL, $invoice->status);
        $this->assertSame(600.0, (float) $invoice->paid_amount);
        $this->assertSame(600.0, $invoice->dueAmount());
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(0, CustomerWallet::count());
    }

    public function test_a_fully_paid_invoice_reduced_credits_the_difference(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 1000.00);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(800.0, (float) $invoice->total);
        $this->assertSame(800.0, (float) $invoice->paid_amount);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertEqualsWithDelta(200.0, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(800.0, app(PaymentAllocationService::class)->appliedTo($invoice));
    }

    public function test_a_fully_paid_invoice_increased_becomes_partial(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 1000.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 1200.00))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(1200.0, (float) $invoice->total);
        $this->assertSame(Invoice::STATUS_PARTIAL, $invoice->status);
        $this->assertSame(1000.0, (float) $invoice->paid_amount);
        $this->assertSame(200.0, $invoice->dueAmount());
    }

    public function test_a_prior_overpayment_is_not_credited_twice_when_the_invoice_is_reduced(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        // 1200 paid on a 1000 invoice: 200 was already credited.
        $this->pay($invoice, 1200.00);

        $this->assertEqualsWithDelta(200.0, (float) $customer->fresh()->credit, 0.001);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertRedirect();

        // Only the 200 the invoice can no longer keep is released: 400 total,
        // not the 600 a raw paid_amount - total would suggest.
        $this->assertEqualsWithDelta(400.0, (float) $customer->fresh()->credit, 0.001);
    }

    public function test_release_reverses_the_newest_allocation_first(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->pay($invoice, 300.00);
        $this->pay($invoice, 300.00);

        $oldest = PaymentAllocation::orderBy('id')->firstOrFail();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 400.00))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(400.0, app(PaymentAllocationService::class)->appliedTo($invoice));
        $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $oldest->fresh()->status);
        $this->assertEqualsWithDelta(300.0, (float) $oldest->fresh()->amount, 0.001);
    }

    public function test_line_items_are_editable_on_a_paid_invoice_and_the_version_records_both_impacts(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $line = $invoice->items()->sole();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 500.00, [
                'items' => [
                    ['id' => $line->id, 'description' => 'Managed hosting (rightsized)', 'quantity' => 1, 'unit_price' => 500.00],
                ],
            ]))
            ->assertRedirect();

        $invoice->refresh();

        // The headline: the lines of an invoice with payments are editable.
        $this->assertSame('Managed hosting (rightsized)', $invoice->items()->sole()->description);

        $version = InvoiceVersion::where('invoice_id', $invoice->id)->orderByDesc('version')->firstOrFail();

        $this->assertSame(InvoiceVersionRecorder::TYPE_EDITED, $version->change_type);
        $this->assertSame(-100.0, (float) $version->payment_impact);
        $this->assertSame(100.0, (float) $version->accounting_impact);
    }

    public function test_a_void_invoice_rejects_item_edits_and_keeps_its_amounts(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $invoice->update(['status' => Invoice::STATUS_VOID]);

        $line = $invoice->items()->sole();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'items' => [
                    ['id' => $line->id, 'description' => $line->description, 'quantity' => 1, 'unit_price' => 500.00],
                ],
            ])
            ->assertSessionHasErrors([
                'items' => 'This invoice is void, cancelled or refunded, so its amounts cannot change. Reissue it or raise an adjustment instead.',
            ]);

        $invoice->refresh();

        $this->assertSame(1000.0, (float) $invoice->amount);
        $this->assertSame(1000.0, (float) $invoice->total);
        $this->assertSame(Invoice::STATUS_VOID, $invoice->status);
    }

    public function test_an_invoice_without_payments_still_follows_the_status_transition_rules(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 100.00);

        // A money status is still not an edit target without payments.
        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 150.00, ['status' => Invoice::STATUS_PAID]))
            ->assertSessionHasErrors('status');

        $this->assertSame(Invoice::STATUS_SENT, $invoice->fresh()->status);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 150.00, ['status' => Invoice::STATUS_OVERDUE]))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(Invoice::STATUS_OVERDUE, $invoice->status);
        $this->assertSame(150.0, (float) $invoice->total);
        $this->assertSame(0.0, (float) $invoice->paid_amount);
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_a_financial_edit_on_a_paid_invoice_requires_a_reason(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $payload = $this->editPayload($invoice->fresh(), 500.00);
        unset($payload['edit_reason']);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $payload)
            ->assertSessionHasErrors([
                'edit_reason' => 'A reason is required when changing an invoice with payments.',
            ]);

        $invoice->refresh();

        $this->assertSame(1000.0, (float) $invoice->total);
        $this->assertSame(600.0, (float) $invoice->paid_amount);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
    }

    public function test_an_edit_that_settles_a_partial_invoice_dispatches_invoice_paid(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        Event::fake([InvoicePaid::class]);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 500.00))
            ->assertRedirect();

        // The edit reduced the total below the money recorded, so the invoice
        // became fully paid: the settlement event must fire exactly once.
        Event::assertDispatchedTimes(InvoicePaid::class, 1);
        Event::assertDispatched(
            InvoicePaid::class,
            fn (InvoicePaid $event): bool => $event->invoice->id === $invoice->id
        );
    }

    public function test_an_edit_that_stays_partial_does_not_dispatch_invoice_paid(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        Event::fake([InvoicePaid::class]);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertRedirect();

        Event::assertNotDispatched(InvoicePaid::class);
    }

    public function test_a_discount_only_edit_above_the_stored_amount_is_rejected_on_an_invoice_with_payments(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'discount' => 5000,
                'edit_reason' => 'Trying a discount-only edit',
            ])
            ->assertSessionHasErrors('discount');

        $invoice->refresh();

        $this->assertSame(1000.0, (float) $invoice->total);
        $this->assertSame(600.0, (float) $invoice->paid_amount);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.001);
    }
}
