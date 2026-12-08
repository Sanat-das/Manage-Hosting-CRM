<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Integrations\ProvisioningResult;
use App\Models\Customer;
use App\Models\Module;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProvisioningEvent;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Modules\Cpanel\Cpanel;
use App\Services\Modules\ModuleManager;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithModuleFixtures;
use Tests\Fixtures\Modules\OkModule\OkModule;
use Tests\TestCase;

/**
 * advanceAfterPayment() must actually consult the product's provisioning
 * module instead of flipping the order straight to active.
 *
 * Before ProvisioningDispatcher existed, an automated module ('cpanel',
 * 'plesk', …) produced `provisioning -> active` with no module call at all, so
 * a paid order looked provisioned while nothing had been created remotely.
 */
class OrderProvisioningDispatchTest extends TestCase
{
    use InteractsWithModuleFixtures;
    use RefreshDatabase;

    private OrderService $orders;

    /** Config the bound OkModule received on its last provision() call. */
    public static array $seenConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpModuleFixtures();
        $this->orders = app(OrderService::class);
    }

    public function test_provisioning_module_runs_and_activates_the_order(): void
    {
        // The primary slug drives resolution now. Bind its builtin driver to
        // the fixture so a real provision() runs without contacting a host.
        $this->app->bind(Cpanel::class, fn () => app(OkModule::class));

        $order = $this->makePaidOrder('cpanel');
        $this->linkProvisioningModule($order->product);
        $this->linkPrimaryCpanel($order->product);

        $result = $this->orders->advanceAfterPayment($order);

        $this->assertSame(Order::STATUS_ACTIVE, $result->fresh()->status);

        // The module was handed a real service instance for this order.
        $service = ServiceInstance::where('order_id', $order->id)->sole();
        $this->assertSame('active', $service->status);

        $this->assertDatabaseHas('provisioning_events', [
            'service_instance_id' => $service->id,
            'event_type' => 'provision',
            'event_status' => 'completed',
        ]);

        // The audit trail distinguishes a real provision from a bare activation.
        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id,
            'from_status' => 'provisioning',
            'to_status' => 'active',
            'notes' => 'Provisioned by module: provisioned',
        ]);
    }

    public function test_provisioning_failure_lands_the_order_in_failed(): void
    {
        // Bind the primary slug's driver so the failing provider below is the
        // one the dispatcher actually invokes.
        $this->app->bind(Cpanel::class, fn () => app(OkModule::class));

        $order = $this->makePaidOrder('cpanel');
        $this->linkProvisioningModule($order->product);
        $this->linkPrimaryCpanel($order->product);

        // Swap the fixture's provider for one that reports failure. resolve()
        // goes through the container, so binding the provider class is enough.
        $this->app->bind(OkModule::class, fn () => new class extends OkModule
        {
            public function provision(ServiceInstance $service, array $config): ProvisioningResult
            {
                return ProvisioningResult::fail('panel refused the account');
            }
        });

        $result = $this->orders->advanceAfterPayment($order);

        $this->assertSame(Order::STATUS_FAILED, $result->fresh()->status);

        $service = ServiceInstance::where('order_id', $order->id)->sole();
        $this->assertSame('pending', $service->status);

        $this->assertDatabaseHas('provisioning_events', [
            'service_instance_id' => $service->id,
            'event_type' => 'provision',
            'event_status' => 'failed',
        ]);
    }

    public function test_module_exception_is_isolated_and_fails_the_order(): void
    {
        // Same binding as above: the throwing provider must be the driver the
        // dispatcher resolves for the primary slug.
        $this->app->bind(Cpanel::class, fn () => app(OkModule::class));

        $order = $this->makePaidOrder('cpanel');
        $this->linkProvisioningModule($order->product);
        $this->linkPrimaryCpanel($order->product);

        $this->app->bind(OkModule::class, fn () => new class extends OkModule
        {
            public function provision(ServiceInstance $service, array $config): ProvisioningResult
            {
                throw new \RuntimeException('connection timed out');
            }
        });

        $result = $this->orders->advanceAfterPayment($order);

        // A throwing module must never escape into the payment path.
        $this->assertSame(Order::STATUS_FAILED, $result->fresh()->status);
        $this->assertDatabaseHas('provisioning_events', [
            'event_type' => 'provision',
            'event_status' => 'failed',
        ]);
    }

    public function test_order_with_no_installed_module_still_activates_but_records_the_gap(): void
    {
        // A provisioning_module that resolves to no driver (not a builtin, no
        // active plugin): the pre-existing behaviour (local hosting/billing
        // records + active) is preserved, but the event row now makes it
        // visible that no remote account was created. Using 'custom' guarantees
        // no driver even though cpanel/plesk etc are now always-builtin.
        $order = $this->makePaidOrder('custom');

        $result = $this->orders->advanceAfterPayment($order);

        $this->assertSame(Order::STATUS_ACTIVE, $result->fresh()->status);
        $this->assertSame(0, ServiceInstance::count());

        $event = ProvisioningEvent::sole();
        $this->assertSame('provision', $event->event_type);
        $this->assertSame('pending', $event->event_status);
        $this->assertNull($event->service_instance_id);
        $this->assertSame('no_provisioning_module', $event->payload['reason']);
        $this->assertSame($order->id, $event->payload['order_id']);

        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id,
            'to_status' => 'active',
            'notes' => 'Activated without a provisioning module — no remote account was created',
        ]);
    }

    public function test_manual_product_never_provisions_even_with_a_module_linked(): void
    {
        // 'manual' is an operator opt-out and must win over a linked
        // provisioning-capable module — otherwise the service would be
        // provisioned while the order sat waiting in 'provisioning'.
        $order = $this->makePaidOrder('manual');
        $this->linkProvisioningModule($order->product);

        $result = $this->orders->advanceAfterPayment($order);

        $this->assertSame(Order::STATUS_PROVISIONING, $result->fresh()->status);
        $this->assertSame(0, ServiceInstance::count());
        $this->assertDatabaseHas('provisioning_events', [
            'event_type' => 'provision',
            'event_status' => 'pending',
            'service_instance_id' => null,
        ]);
    }

    public function test_module_resolution_uses_the_primary_module_even_when_a_plugin_link_is_enabled(): void
    {
        // A link carries config for the chosen module; it is not an alternative
        // provisioning route that can replace the primary slug.
        $dispatcher = app(ProvisioningDispatcher::class);
        $order = $this->makePaidOrder('cpanel');
        $this->linkProvisioningModule($order->product);

        $this->assertSame('cpanel', $dispatcher->moduleFor($order->product->fresh()));
    }

    public function test_module_resolution_accepts_an_active_plugin_slug_as_the_primary_module(): void
    {
        $manager = app(ModuleManager::class);
        $manager->reconcile();
        $manager->activate($manager->find('ok-module'));

        $product = Product::create([
            'name' => 'Plugin Primary',
            'price' => 100,
            'provisioning_module' => 'ok-module',
        ]);

        // No product_module link exists: the primary slug alone is enough.
        $this->assertSame(0, ProductModule::where('product_id', $product->id)->count());
        $this->assertSame('ok-module', app(ProvisioningDispatcher::class)->moduleFor($product));
    }

    public function test_plugin_global_config_merges_under_the_link_config(): void
    {
        $order = $this->makePaidOrder('ok-module');
        $module = $this->linkProvisioningModule($order->product);

        // Global credentials on the Module row; the link was seeded with
        // defaults, including a blank secret that must not shadow them.
        $module->update(['config' => ['greeting' => 'global-hi', 'secret' => 'global-secret']]);
        ProductModule::where('product_id', $order->product->id)->update([
            'config' => ['greeting' => 'link-hi', 'secret' => ''],
        ]);

        $this->app->bind(OkModule::class, fn () => new class extends OkModule
        {
            public function provision(ServiceInstance $service, array $config): ProvisioningResult
            {
                OrderProvisioningDispatchTest::$seenConfig = $config;

                return ProvisioningResult::ok('provisioned');
            }
        });

        self::$seenConfig = [];
        $this->orders->advanceAfterPayment($order);

        $this->assertSame('link-hi', self::$seenConfig['greeting'] ?? null);
        $this->assertSame('global-secret', self::$seenConfig['secret'] ?? null);
    }

    public function test_disabling_a_module_link_does_not_change_module_resolution(): void
    {
        $dispatcher = app(ProvisioningDispatcher::class);
        $product = Product::create([
            'name' => 'Plugin Primary With Link',
            'price' => 100,
            'provisioning_module' => 'ok-module',
        ]);
        $this->linkProvisioningModule($product);

        $this->assertSame('ok-module', $dispatcher->moduleFor($product->fresh()));

        ProductModule::where('product_id', $product->id)->update(['enabled' => false]);

        $this->assertSame('ok-module', $dispatcher->moduleFor($product->fresh()));
    }

    // ─────────────────────────── helpers ───────────────────────────

    /**
     * cPanel needs a `plan` option before its driver runs. The config lives on
     * the link for the primary slug — other links are not a route, but they
     * still carry that slug's configuration.
     */
    private function linkPrimaryCpanel(Product $product): void
    {
        ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => 'cpanel',
            'enabled' => true,
            'provisioning_mode' => ProductModule::PROVISIONING_MODE_AUTO,
            'config' => ['plan' => 'starter'],
        ]);
    }

    private function linkProvisioningModule(Product $product): Module
    {
        $manager = app(ModuleManager::class);
        $manager->reconcile();

        $module = $manager->find('ok-module');
        $manager->activate($module);

        ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => $module->slug,
            'enabled' => true,
            'config' => ['greeting' => 'hi'],
        ]);

        return $module->fresh();
    }

    private function makePaidOrder(string $provisioningModule): Order
    {
        $user = User::factory()->create();
        $customer = Customer::create(['user_id' => $user->id, 'status' => 'active']);

        $product = Product::create([
            'name' => 'Hosting '.$provisioningModule,
            'price' => 100,
            'provisioning_module' => $provisioningModule,
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-'.date('Y').'-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'status' => Order::STATUS_PENDING,
        ]);

        return $this->orders->markPaid($order);
    }
}
