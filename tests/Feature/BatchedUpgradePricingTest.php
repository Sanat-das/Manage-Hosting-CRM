<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPricing;
use App\Models\ProductUpgradePath;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\UpgradeQuoteService;
use App\Support\AppSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression coverage for the batched per-target pricing lookup shared by the
 * admin and client upgrade step-1 pages: N upgrade targets cost one
 * product_pricing cycle query, and both surfaces offer the same pair/quote.
 */
class BatchedUpgradePricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetScopedInstances();

        $ref = new \ReflectionClass(AppSettings::class);
        $prop = $ref->getProperty('cache');
        $prop->setValue(null, null);

        Carbon::setTestNow(Carbon::parse('2026-01-26'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-26'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function product(string $name, float $price): Product
    {
        return Product::create([
            'name' => $name,
            'is_bundle' => false,
            'price' => $price,
            'billing_cycle' => 'monthly',
            'show_in_order' => true,
            'only_admin' => false,
            'status' => 'active',
        ]);
    }

    private function price(Product $product, float $price, string $cycle = 'monthly'): ProductPricing
    {
        return $product->pricing()->create([
            'billing_cycle' => $cycle,
            'price' => $price,
            'setup_fee' => 0,
        ]);
    }

    private function path(Product $from, Product $to): ProductUpgradePath
    {
        return ProductUpgradePath::create([
            'from_product_id' => $from->id,
            'to_product_id' => $to->id,
            'enabled' => true,
            'direction' => 'both',
        ]);
    }

    private function customer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'company' => 'Batched Upgrade Corp',
            'status' => 'active',
        ]);
    }

    private function order(Customer $customer, Product $from, float $unitPrice): Order
    {
        $order = Order::create([
            'customer_id' => $customer->id,
            'product_id' => $from->id,
            'order_number' => 'ORD-'.date('Y').'-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => $unitPrice,
            'status' => Order::STATUS_ACTIVE,
            'next_billing_date' => '2026-02-15',
            'last_billing_date' => '2026-01-16',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $from->id,
            'product_name' => $from->name,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'total' => $unitPrice,
            'next_billing_date' => '2026-02-15',
        ]);

        return $order;
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $permission = Permission::firstOrCreate(
            ['name' => 'product-upgrades.view'],
            ['label' => 'View upgrade requests'],
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->assignRole('admin');

        return $user;
    }

    public function test_admin_and_client_offer_identical_upgrade_pair(): void
    {
        $from = $this->product('Basic Hosting', 100);
        $this->price($from, 100);
        $to = $this->product('Pro Hosting', 200);
        $this->price($to, 200);
        $this->path($from, $to);

        $customer = $this->customer();
        $order = $this->order($customer, $from, 100);

        $quote = app(UpgradeQuoteService::class)->quote($order, $to, null, 'monthly');
        $payable = '₹'.number_format((float) $quote['payable'], 2);

        $adminContent = $this->actingAs($this->admin())
            ->get(route('admin.orders.upgrade', $order))
            ->assertOk()
            ->getContent();

        $clientContent = $this->actingAs($customer->user)
            ->get(route('client.hosting.upgrade', $order))
            ->assertOk()
            ->getContent();

        foreach ([$adminContent, $clientContent] as $content) {
            $this->assertStringContainsString($to->name, $content);
            $this->assertStringContainsString('Monthly', $content);
            $this->assertStringContainsString($payable, $content);
        }
    }

    public function test_multiple_targets_issue_a_single_pricing_cycle_query(): void
    {
        $from = $this->product('Basic Hosting', 100);
        $this->price($from, 100);

        $targets = [];

        foreach ([['Pro Hosting', 200], ['Business Hosting', 250], ['Ultra Hosting', 300]] as [$name, $price]) {
            $target = $this->product($name, $price);
            $this->price($target, $price);
            $this->path($from, $target);
            $targets[] = $target;
        }

        $customer = $this->customer();
        $order = $this->order($customer, $from, 100);

        $capture = function (callable $request): array {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $content = $request();

            DB::disableQueryLog();

            $cycleQueries = array_values(array_filter(
                DB::getQueryLog(),
                fn (array $entry): bool => str_contains($entry['query'], 'from "product_pricing"')
                    && str_contains($entry['query'], '"billing_cycle" in ('),
            ));

            return [$content, $cycleQueries];
        };

        [$adminContent, $adminQueries] = $capture(fn (): string => $this->actingAs($this->admin())
            ->get(route('admin.orders.upgrade', $order))
            ->assertOk()
            ->getContent());

        $this->assertCount(1, $adminQueries);

        [$clientContent, $clientQueries] = $capture(fn (): string => $this->actingAs($customer->user)
            ->get(route('client.hosting.upgrade', $order))
            ->assertOk()
            ->getContent());

        $this->assertCount(1, $clientQueries);

        foreach ([$adminContent, $clientContent] as $content) {
            foreach ($targets as $target) {
                $this->assertStringContainsString($target->name, $content);
            }
        }
    }
}
