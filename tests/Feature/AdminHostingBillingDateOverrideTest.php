<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\HostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Billing tab's date guards are warnings, not blocks: a renewal date that
 * runs the schedule backwards is still saved, and the admin is told about the
 * double-billing risk. The tab edits ONE date (the service's renewal date);
 * the next invoice date and the account due date are read-only context.
 */
class AdminHostingBillingDateOverrideTest extends TestCase
{
    use RefreshDatabase;

    public function test_renewal_date_before_the_next_invoice_date_warns_but_is_saved(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(itemAttributes: [
            'next_billing_date' => '2027-12-08',
            'next_invoice_date' => '2027-12-08',
        ]);

        $response = $this->actingAs($admin)->put(route('admin.hosting.update-billing', $fixture['account']), [
            'next_billing_date' => '2027-06-15',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('warning', fn ($message) => str_contains((string) $message, "Billing info for Product/Service {$fixture['account']->username} updated, but "));
        $response->assertSessionHas('warning', fn ($message) => str_contains((string) $message, 'before the next invoice date (2027-12-08)'));
        $response->assertSessionMissing('success');

        $this->assertDatabaseHas('order_items', [
            'id' => $fixture['item']->id,
            'next_billing_date' => '2027-06-15 00:00:00',
            'next_invoice_date' => '2027-06-15 00:00:00',
        ]);
    }

    public function test_renewal_date_before_the_last_billing_date_warns_but_is_saved(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(
            itemAttributes: ['next_invoice_date' => null],
            orderAttributes: ['last_billing_date' => '2027-06-01'],
        );

        $response = $this->actingAs($admin)->put(route('admin.hosting.update-billing', $fixture['account']), [
            'next_billing_date' => '2027-03-15',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('warning', fn ($message) => str_contains((string) $message, 'before the last billing date (2027-06-01)'));
        $response->assertSessionMissing('success');

        $this->assertDatabaseHas('order_items', [
            'id' => $fixture['item']->id,
            'next_billing_date' => '2027-03-15 00:00:00',
            'next_invoice_date' => '2027-03-15 00:00:00',
        ]);
    }

    public function test_renewal_date_after_the_pointers_keeps_the_success_flash(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(itemAttributes: [
            'next_billing_date' => '2027-03-15',
            'next_invoice_date' => '2027-03-15',
        ]);

        $response = $this->actingAs($admin)->put(route('admin.hosting.update-billing', $fixture['account']), [
            'next_billing_date' => '2027-06-15',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $response->assertSessionMissing('warning');

        $this->assertDatabaseHas('order_items', [
            'id' => $fixture['item']->id,
            'next_billing_date' => '2027-06-15 00:00:00',
            'next_invoice_date' => '2027-06-15 00:00:00',
        ]);
    }

    public function test_a_date_equal_to_the_pointers_does_not_warn(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(
            itemAttributes: [
                'next_billing_date' => '2027-06-15',
                'next_invoice_date' => '2027-06-15',
            ],
            orderAttributes: ['last_billing_date' => '2027-06-15'],
        );

        $response = $this->actingAs($admin)->put(route('admin.hosting.update-billing', $fixture['account']), [
            'next_billing_date' => '2027-06-15',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $response->assertSessionMissing('warning');
    }

    public function test_both_risks_are_reported_together(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(
            itemAttributes: ['next_invoice_date' => '2027-12-08'],
            orderAttributes: ['last_billing_date' => '2027-06-01'],
        );

        $response = $this->actingAs($admin)->put(route('admin.hosting.update-billing', $fixture['account']), [
            'next_billing_date' => '2027-03-15',
        ]);

        $response->assertRedirect();
        $response->assertSessionMissing('success');
        $response->assertSessionHas('warning', fn ($message) => str_contains((string) $message, 'before the last billing date (2027-06-01)')
            && str_contains((string) $message, 'before the next invoice date (2027-12-08)'));
    }

    public function test_an_absent_date_keeps_an_ended_schedule_ended(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(
            itemAttributes: [
                'next_billing_date' => null,
                'next_invoice_date' => null,
            ],
            orderAttributes: [
                'next_billing_date' => '2027-03-15',
                'next_invoice_date' => '2027-03-15',
            ],
        );

        // The trap: the order summary still carries a date, so a fallback to it
        // would silently re-arm the service's intentionally ended schedule.
        $this->assertNotNull($fixture['order']->next_billing_date);
        $this->assertNotNull($fixture['order']->next_invoice_date);

        $response = $this->actingAs($admin)->put(route('admin.hosting.update-billing', $fixture['account']), [
            'payment_method' => 'bank_transfer',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('order_items', [
            'id' => $fixture['item']->id,
            'next_billing_date' => null,
            'next_invoice_date' => null,
        ]);

        $this->assertDatabaseHas('orders', [
            'id' => $fixture['order']->id,
            'payment_method' => 'bank_transfer',
        ]);
    }

    public function test_edit_page_shows_one_editable_renewal_date_and_read_only_context(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(itemAttributes: [
            'next_billing_date' => '2027-03-15',
            'next_invoice_date' => '2027-12-08',
        ]);
        $fixture['account']->update(['next_due_date' => '2027-01-01']);

        $response = $this->actingAs($admin)->get(route('admin.hosting.edit', $fixture['account']));

        $response->assertOk();
        $response->assertSee('Next renewal date');
        $response->assertDontSee('name="next_due_date"', false);
        $response->assertSee('Next invoice date: Dec 8, 2027');
        $response->assertSee('Account due date: Jan 1, 2027');
        $response->assertSee('value="2027-03-15"', false);
        $response->assertSee('id="next-billing-help"', false);
        $response->assertSee('id="next-billing-risk"', false);
        $response->assertSee('data-next-invoice-date="2027-12-08"', false);
        $response->assertSee('role="status"', false);
    }

    public function test_the_form_does_not_prefill_an_ended_schedule_from_the_order_summary(): void
    {
        $admin = $this->adminUser(['hosting.view', 'hosting.edit']);
        $fixture = $this->makeBillingFixture(
            itemAttributes: [
                'next_billing_date' => null,
                'next_invoice_date' => null,
            ],
            orderAttributes: [
                'next_billing_date' => '2027-03-15',
                'next_invoice_date' => '2027-03-15',
            ],
        );

        $this->assertNotNull($fixture['order']->next_billing_date);
        $this->assertNotNull($fixture['order']->next_invoice_date);

        $response = $this->actingAs($admin)->get(route('admin.hosting.edit', $fixture['account']));

        $response->assertOk();
        $response->assertSee('id="next_billing_date"', false);
        $response->assertDontSee('value="2027-03-15"', false);
    }

    // ---------------------------------------------------------- helpers

    /**
     * A service account with one order line, the shape the Billing tab edits.
     *
     * @param  array<string, mixed>  $itemAttributes
     * @param  array<string, mixed>  $orderAttributes
     * @return array{customer: Customer, product: Product, order: Order, item: OrderItem, account: HostingAccount}
     */
    private function makeBillingFixture(array $itemAttributes = [], array $orderAttributes = []): array
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        $order = $this->makeOrder($customer, $product, $orderAttributes);

        $item = OrderItem::create(array_merge([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'unit_price' => 100.00,
            'total' => 100.00,
            'next_billing_date' => '2027-03-15',
        ], $itemAttributes));

        $account = $this->makeHostingAccount($customer, $product, $order);

        return compact('customer', 'product', 'order', 'item', 'account');
    }

    private function makeHostingAccount(Customer $customer, Product $product, Order $order): HostingAccount
    {
        return HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'username' => 'billing_override_acct',
            'status' => HostingService::STATUS_ACTIVE,
        ]);
    }

    private function adminUser(array $permissionNames = ['hosting.view', 'hosting.edit']): User
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        $permissionIds = [];

        foreach ($permissionNames as $name) {
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                ['label' => ucwords(str_replace('.', ' ', $name))]
            );
            $permissionIds[] = $permission->id;
        }

        $adminRole->permissions()->sync($permissionIds);
        $user->assignRole('admin');

        return $user;
    }

    private function makeCustomer(): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Billing Date Override Corp',
            'status' => 'active',
        ]);
    }

    private function makeProduct(): Product
    {
        return Product::create([
            'name' => 'Shared Hosting',
            'price' => 100.00,
            'billing_cycle' => 'monthly',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(Customer $customer, Product $product, array $attributes = []): Order
    {
        return Order::create(array_merge([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-'.date('Y').'-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'status' => Order::STATUS_ACTIVE,
            'next_billing_date' => '2027-03-15',
        ], $attributes));
    }
}
