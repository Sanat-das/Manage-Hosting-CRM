<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\ViewModels\Admin\UpcomingRenewalsViewModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpcomingRenewalsViewModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_hosting_renewals_use_order_next_billing_date_when_next_due_date_is_null(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();

        $inWindowOrder = $this->makeActiveOrder($customer, $product, now()->addDays(5)->toDateString());
        $inWindow = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_id' => $inWindowOrder->id,
            'username' => 'renewals_in_window',
            'status' => 'active',
            'next_due_date' => null,
        ]);

        $outOfWindowOrder = $this->makeActiveOrder($customer, $product, now()->addDays(60)->toDateString());
        $outOfWindow = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_id' => $outOfWindowOrder->id,
            'username' => 'renewals_out_of_window',
            'status' => 'active',
            'next_due_date' => null,
        ]);

        $view = new UpcomingRenewalsViewModel;

        $this->assertTrue($view->hostingRenewals->contains('id', $inWindow->id));
        $this->assertFalse($view->hostingRenewals->contains('id', $outOfWindow->id));
        $this->assertSame(1, $view->hostingCount);
    }

    // ---------------------------------------------------------- helpers

    private function makeCustomer(): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Renewals Test Corp',
            'status' => 'active',
        ]);
    }

    private function makeProduct(): Product
    {
        return Product::create([
            'name' => 'Renewals Test Hosting',
            'price' => 499.00,
            'billing_cycle' => 'monthly',
            'status' => 'active',
        ]);
    }

    private function makeActiveOrder(Customer $customer, Product $product, string $nextBillingDate): Order
    {
        return Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => (float) $product->price,
            'status' => Order::STATUS_ACTIVE,
            'next_billing_date' => $nextBillingDate,
        ]);
    }
}
