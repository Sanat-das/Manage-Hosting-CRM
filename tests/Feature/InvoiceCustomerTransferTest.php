<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceVersionRecorder;
use App\Services\Billing\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Customer reassignment of an invoice: the document, its payments and
 * allocations and its still-unused overpayment credit move together, GST is
 * recomputed for the new place of supply, and the movement is versioned.
 *
 * Payments and allocation rows are never rewritten, and an invoice that is
 * terminal, order-linked, or whose linked credit was already spent is refused.
 */
final class InvoiceCustomerTransferTest extends TestCase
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

    private function customer(string $stateCode = '27', float $credit = 0.0, ?string $taxId = null): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'state_code' => $stateCode,
            'tax_id' => $taxId,
            'status' => 'active',
            'credit' => $credit,
        ]);
    }

    /**
     * An invoice raised through the billing engine, so its lines exist the
     * way the application writes them.
     */
    private function billedInvoice(Customer $customer, float $amount, ?string $stateCode = '27'): Invoice
    {
        return app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => $amount,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount],
        ], $stateCode);
    }

    private function pay(Invoice $invoice, float $amount): void
    {
        app(BillingService::class)->recordPayment($invoice->id, $amount, 'bank_transfer');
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

    private function transferPayload(Customer $to, array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $to->id,
            'reason' => 'Account merged into the new customer',
            'move_credit' => 1,
        ], $overrides);
    }

    public function test_an_unpaid_invoice_transfers_and_recomputes_gst_for_the_new_place_of_supply(): void
    {
        $this->enableGst();

        $from = $this->customer('27');
        $to = $this->customer('29', taxId: '29BBBBB0000B1Z5');
        $to->user->update(['address_line1' => '1 New Street', 'city' => 'Bengaluru', 'state' => 'Karnataka']);

        $invoice = $this->billedInvoice($from, 1000.00, '27');

        // Intra-state before the transfer: CGST + SGST.
        $this->assertSame(90.0, (float) $invoice->cgst_amount);
        $this->assertSame(90.0, (float) $invoice->sgst_amount);
        $this->assertSame(0.0, (float) $invoice->igst_amount);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to))
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $invoice->refresh();

        $this->assertSame($to->id, (int) $invoice->customer_id);
        $this->assertSame($to->full_name, $invoice->billing_name);
        $this->assertSame($to->user->email, $invoice->billing_email);
        $this->assertSame($to->user->formatted_address, $invoice->billing_address);
        $this->assertSame('29BBBBB0000B1Z5', $invoice->customer_gstin);

        // Inter-state after the transfer: IGST only, same total.
        $this->assertSame('29', $invoice->place_of_supply_code);
        $this->assertSame(180.0, (float) $invoice->igst_amount);
        $this->assertSame(0.0, (float) $invoice->cgst_amount);
        $this->assertSame(0.0, (float) $invoice->sgst_amount);
        $this->assertSame(180.0, (float) $invoice->tax);
        $this->assertSame(1180.0, (float) $invoice->total);

        $version = InvoiceVersion::where('invoice_id', $invoice->id)->orderByDesc('version')->firstOrFail();

        $this->assertSame(InvoiceVersionRecorder::TYPE_EDITED, $version->change_type);
        $this->assertSame('Account merged into the new customer', $version->reason);
        $this->assertArrayHasKey('invoice.customer_id', $version->changed_fields);
    }

    public function test_a_paid_invoice_transfers_with_its_payments_allocations_and_overpayment_credit(): void
    {
        $from = $this->customer();
        $to = $this->customer();

        $invoice = $this->billedInvoice($from, 1000.00);
        $this->pay($invoice, 1200.00);

        // The 200 overpayment became wallet credit on the old customer.
        $this->assertEqualsWithDelta(200.0, (float) $from->fresh()->credit, 0.001);

        $paymentAttributes = Payment::orderBy('id')->get()->map->getAttributes()->all();
        $allocationAttributes = PaymentAllocation::orderBy('id')->get()->map->getAttributes()->all();

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to))
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Overpayment credit moved'));

        $invoice->refresh();

        // The money rows are untouched: only the invoice changed hands.
        $this->assertSame($paymentAttributes, Payment::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($allocationAttributes, PaymentAllocation::orderBy('id')->get()->map->getAttributes()->all());

        $this->assertSame($to->id, (int) $invoice->customer_id);
        $this->assertSame(1000.0, (float) $invoice->paid_amount);
        $this->assertSame(1000.0, app(PaymentAllocationService::class)->appliedTo($invoice));

        // The linked overpayment credit moved with the invoice.
        $this->assertEqualsWithDelta(0.0, (float) $from->fresh()->credit, 0.001);
        $this->assertEqualsWithDelta(200.0, (float) $to->fresh()->credit, 0.001);

        $this->assertSame(3, CustomerWallet::count());
        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $from->id,
            'invoice_id' => $invoice->id,
            'type' => 'debit',
            'balance_type' => 'credit',
            'amount' => 200.00,
        ]);
        $this->assertDatabaseHas('customer_wallet', [
            'customer_id' => $to->id,
            'invoice_id' => $invoice->id,
            'type' => 'credit',
            'balance_type' => 'credit',
            'amount' => 200.00,
        ]);
    }

    public function test_the_credit_is_left_alone_when_move_credit_is_not_requested(): void
    {
        $from = $this->customer();
        $to = $this->customer();

        $invoice = $this->billedInvoice($from, 1000.00);
        $this->pay($invoice, 1200.00);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to, ['move_credit' => 0]))
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'No overpayment credit moved'));

        $invoice->refresh();

        $this->assertSame($to->id, (int) $invoice->customer_id);
        $this->assertEqualsWithDelta(200.0, (float) $from->fresh()->credit, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $to->fresh()->credit, 0.001);
        $this->assertSame(1, CustomerWallet::count());
    }

    public function test_credit_already_consumed_blocks_the_transfer_and_changes_nothing(): void
    {
        $from = $this->customer();
        $to = $this->customer();

        $invoice = $this->billedInvoice($from, 1000.00);
        $this->pay($invoice, 1200.00);

        // The 200 credit was spent elsewhere: the wallet no longer backs it.
        $from->update(['credit' => 50.00]);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to))
            ->assertSessionHasErrors([
                'move_credit' => 'The credit from this invoice has already been used. Reconcile the customer wallet before transferring.',
            ]);

        $invoice->refresh();

        $this->assertSame($from->id, (int) $invoice->customer_id);
        $this->assertEqualsWithDelta(50.0, (float) $from->fresh()->credit, 0.001);
        $this->assertSame(1, CustomerWallet::count());
    }

    public function test_an_order_linked_invoice_cannot_be_transferred(): void
    {
        $from = $this->customer();
        $to = $this->customer();

        $invoice = $this->billedInvoice($from, 1000.00);

        $order = Order::create([
            'customer_id' => $from->id,
            'product_id' => 1,
            'order_number' => 'ORD-2026-0001',
            'total' => 1000.00,
        ]);
        $invoice->update(['order_id' => $order->id]);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to))
            ->assertSessionHasErrors([
                'customer_id' => 'This invoice is tied to an order. Reassign the order, or raise a credit note and a new invoice instead.',
            ]);

        $this->assertSame($from->id, (int) $invoice->fresh()->customer_id);
    }

    public function test_a_void_invoice_cannot_be_transferred(): void
    {
        $from = $this->customer();
        $to = $this->customer();

        $invoice = $this->billedInvoice($from, 1000.00);
        $invoice->update(['status' => Invoice::STATUS_VOID]);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to))
            ->assertSessionHasErrors([
                'invoice' => 'A void, cancelled or refunded invoice cannot be reassigned.',
            ]);

        $this->assertSame($from->id, (int) $invoice->fresh()->customer_id);
    }

    public function test_an_invoice_cannot_be_transferred_to_its_current_customer(): void
    {
        $from = $this->customer();
        $invoice = $this->billedInvoice($from, 1000.00);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($from))
            ->assertSessionHasErrors([
                'customer_id' => 'The invoice already belongs to this customer.',
            ]);

        $this->assertSame($from->id, (int) $invoice->fresh()->customer_id);
    }

    public function test_a_user_without_the_edit_permission_cannot_transfer(): void
    {
        $from = $this->customer();
        $to = $this->customer();
        $invoice = $this->billedInvoice($from, 1000.00);

        $viewer = User::factory()->create();
        $viewer->assignRole('viewer');

        $this->actingAs($viewer)
            ->post(route('admin.invoices.transfer', $invoice), $this->transferPayload($to))
            ->assertForbidden();

        $this->assertSame($from->id, (int) $invoice->fresh()->customer_id);
    }

    public function test_a_transfer_requires_a_reason(): void
    {
        $from = $this->customer();
        $to = $this->customer();
        $invoice = $this->billedInvoice($from, 1000.00);

        $this->actingAsEditor()
            ->post(route('admin.invoices.transfer', $invoice), [
                'customer_id' => $to->id,
                'move_credit' => 1,
            ])
            ->assertSessionHasErrors('reason');

        $this->assertSame($from->id, (int) $invoice->fresh()->customer_id);
    }
}
