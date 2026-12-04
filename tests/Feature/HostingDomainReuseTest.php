<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostingDomainReuseTest extends TestCase
{
    use RefreshDatabase;

    private const SHARED_DOMAIN = 'northhimalayaholidays.com';

    public function test_admin_can_create_two_products_with_the_same_host_domain(): void
    {
        $this->actingAsAdminWithCreatePermission();

        $customer = $this->makeCustomer();
        $firstProduct = $this->makeProduct('First Hosting Plan');
        $secondProduct = $this->makeProduct('Second Hosting Plan');

        foreach ([$firstProduct, $secondProduct] as $product) {
            $this->post(route('admin.hosting.store'), [
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'host_domain' => self::SHARED_DOMAIN,
            ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();
        }

        $accounts = HostingAccount::query()
            ->where('host_domain', self::SHARED_DOMAIN)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $accounts);
        $this->assertSame([$firstProduct->id, $secondProduct->id], $accounts->pluck('product_id')->all());
    }

    public function test_api_can_create_two_products_with_the_same_host_domain(): void
    {
        $user = $this->makeAdminWithCreatePermission();
        $customer = $this->makeCustomer();
        $firstProduct = $this->makeProduct('First API Hosting Plan');
        $secondProduct = $this->makeProduct('Second API Hosting Plan');

        foreach ([$firstProduct, $secondProduct] as $product) {
            $this->actingAs($user, 'sanctum')
                ->postJson(route('api.hosting.store'), [
                    'customer_id' => $customer->id,
                    'product_id' => $product->id,
                    'host_domain' => self::SHARED_DOMAIN,
                ])
                ->assertCreated()
                ->assertJsonPath('data.host_domain', self::SHARED_DOMAIN);
        }

        $this->assertSame(2, HostingAccount::query()->where('host_domain', self::SHARED_DOMAIN)->count());
    }

    private function actingAsAdminWithCreatePermission(): self
    {
        return $this->actingAs($this->makeAdminWithCreatePermission());
    }

    private function makeAdminWithCreatePermission(): User
    {
        $user = User::factory()->create();
        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $permission = Permission::firstOrCreate(['name' => 'hosting.create'], ['label' => 'Hosting create']);
        $adminRole->permissions()->syncWithoutDetaching($permission->id);
        $user->assignRole('admin');

        return $user;
    }

    private function makeCustomer(): Customer
    {
        $user = User::factory()->create();

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Test Corp '.uniqid(),
            'status' => 'active',
        ]);
    }

    private function makeProduct(string $name): Product
    {
        return Product::create([
            'name' => $name,
            'price' => 100.00,
            'billing_cycle' => 'monthly',
            'show_in_order' => true,
            'status' => 'active',
        ]);
    }
}
