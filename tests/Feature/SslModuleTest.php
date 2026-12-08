<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Integrations\Capabilities\ProvisioningModule;
use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProvisioningEvent;
use App\Models\Role;
use App\Models\ServiceInstance;
use App\Models\SslCertificate;
use App\Models\User;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The SSL module is the first service module that owns no Server or VM: its
 * provider is product configuration, and an unconfigured provider must fail
 * closed instead of recording a certificate that does not exist.
 */
final class SslModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_exposes_ssl_as_a_serverless_service_module(): void
    {
        $registry = app(IntegrationRegistry::class);

        $this->assertTrue($registry->has('ssl'));
        $this->assertInstanceOf(ProvisioningModule::class, $registry->instanceFor('ssl'));
        $this->assertSame(['ssl_certificate'], $registry->productTypesFor('ssl'));
        $this->assertSame('SSL Certificate Provisioning', $registry->nameFor('ssl'));
    }

    public function test_product_accepts_a_ssl_certificate_type_for_the_ssl_module(): void
    {
        $this->actingAsProductAdmin();

        $this->post(route('admin.products.store'), $this->payload([
            'provisioning_module' => 'ssl|auto',
            'product_type' => 'ssl_certificate',
        ]))->assertSessionHasNoErrors();

        $product = Product::where('name', 'SSL Plan')->firstOrFail();
        $this->assertSame('ssl', $product->provisioning_module);
        $this->assertSame('ssl_certificate', $product->product_type);
    }

    public function test_product_rejects_a_type_the_ssl_module_does_not_declare(): void
    {
        $this->actingAsProductAdmin();

        $this->post(route('admin.products.store'), $this->payload([
            'provisioning_module' => 'ssl|auto',
            'product_type' => 'vps',
        ]))->assertSessionHasErrors('product_type');
    }

    public function test_product_edit_renders_the_ssl_provider_configuration_card(): void
    {
        $this->actingAsProductAdmin();
        $product = Product::create([
            'name' => 'SSL Plan',
            'price' => 100,
            'provisioning_module' => 'ssl',
            'product_type' => 'ssl_certificate',
        ]);
        ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => 'ssl',
            'enabled' => true,
            'config' => [],
        ]);

        $this->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('SSL certificate provider')
            ->assertSee('name="config[provider]"', false)
            ->assertSee('name="config[api_url]"', false)
            ->assertSee('name="config[api_key]"', false);
    }

    public function test_unconfigured_provider_fails_closed_without_recording_a_certificate(): void
    {
        $order = $this->paidSslOrder();

        $this->assertSame(Order::STATUS_FAILED, $order->fresh()->status);
        $this->assertSame(0, SslCertificate::count());

        $event = ProvisioningEvent::where('event_type', 'provision')->latest('id')->firstOrFail();
        $this->assertSame('failed', $event->event_status);
        $this->assertStringContainsString('SSL provider is not configured', (string) json_encode($event->result));
    }

    public function test_configured_provider_issues_the_certificate_and_records_it(): void
    {
        Http::fake([
            'https://ca.example.test/*' => Http::response([
                'id' => 'CERT-123',
                'status' => 'active',
                'issued_at' => '2026-12-05',
                'expires_at' => '2027-12-05',
            ]),
        ]);

        $order = $this->paidSslOrder([
            'provider' => 'custom',
            'api_url' => 'https://ca.example.test',
            'api_key' => 'secret-key',
            'certificate_type' => 'wildcard',
            'verify_tls' => true,
            'csr' => '-----BEGIN CERTIFICATE REQUEST-----',
            'san' => 'www.example.test',
            'approver_email' => 'admin@example.test',
        ]);

        $this->assertSame(Order::STATUS_ACTIVE, $order->fresh()->status);

        $service = ServiceInstance::where('order_id', $order->id)->sole();
        $this->assertSame('active', $service->status);
        $this->assertSame('CERT-123', $service->external_id);

        $certificate = SslCertificate::where('order_id', $order->id)->sole();
        $this->assertSame('example.test', $certificate->domain_name);
        $this->assertSame('custom', $certificate->provider);
        $this->assertSame('active', $certificate->status);
        $this->assertSame('2027-12-05', $certificate->expiry_date->toDateString());

        Http::assertSent(fn ($request): bool => $request->url() === 'https://ca.example.test/certificates'
            && $request->hasHeader('Authorization', 'Bearer secret-key')
            && ($request->data()['certificate_type'] ?? null) === 'wildcard'
            && ($request->data()['csr'] ?? null) === '-----BEGIN CERTIFICATE REQUEST-----'
            && ($request->data()['san'] ?? null) === 'www.example.test'
            && ($request->data()['approver_email'] ?? null) === 'admin@example.test');
    }

    public function test_provider_rejection_keeps_the_service_pending(): void
    {
        Http::fake([
            'https://ca.example.test/*' => Http::response(['message' => 'Domain not allowed'], 422),
        ]);

        $order = $this->paidSslOrder([
            'provider' => 'custom',
            'api_url' => 'https://ca.example.test',
            'api_key' => 'secret-key',
        ]);

        $this->assertSame(Order::STATUS_FAILED, $order->fresh()->status);
        $this->assertSame('pending', ServiceInstance::where('order_id', $order->id)->sole()->status);
        $this->assertSame(0, SslCertificate::count());
    }

    public function test_already_provisioned_recognises_a_service_external_id(): void
    {
        $dispatcher = app(ProvisioningDispatcher::class);
        $user = User::factory()->create();
        $customer = Customer::create(['user_id' => $user->id, 'status' => 'active']);
        $product = Product::create([
            'name' => 'SSL External',
            'price' => 100,
            'provisioning_module' => 'ssl',
            'product_type' => 'ssl_certificate',
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-SSL-EXTERNAL',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'status' => Order::STATUS_ACTIVE,
        ]);

        ServiceInstance::create([
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'service_tag' => 'SVC-SSL-EXTERNAL',
            'username' => 'ssl-external',
            'status' => 'active',
            'external_id' => 'CERT-999',
        ]);

        $this->assertTrue($dispatcher->alreadyProvisioned($order));

        ServiceInstance::where('order_id', $order->id)->update(['external_id' => null]);

        $this->assertFalse($dispatcher->alreadyProvisioned($order->fresh()));
    }

    public function test_hosting_show_lists_linked_ssl_certificates(): void
    {
        Http::fake([
            'https://ca.example.test/*' => Http::response([
                'id' => 'CERT-SHOW-1',
                'status' => 'active',
                'issued_at' => '2026-12-05',
                'expires_at' => '2027-12-05',
            ]),
        ]);

        $order = $this->paidSslOrder([
            'provider' => 'custom',
            'api_url' => 'https://ca.example.test',
            'api_key' => 'secret-key',
        ]);
        $account = HostingAccount::where('order_id', $order->id)->firstOrFail();
        $certificate = SslCertificate::where('order_id', $order->id)->sole();

        $this->actingAsProductAdmin(['hosting.view']);

        $this->get(route('admin.hosting.show', $account))
            ->assertOk()
            ->assertSee('SSL certificates')
            ->assertSee('example.test')
            ->assertSee('Custom')
            ->assertSee(route('admin.ssl.show', $certificate), false);
    }

    // ─────────────────────────── helpers ───────────────────────────

    /** @param array<string, mixed> $moduleConfig */
    private function paidSslOrder(array $moduleConfig = []): Order
    {
        $user = User::factory()->create();
        $customer = Customer::create(['user_id' => $user->id, 'status' => 'active']);

        $product = Product::create([
            'name' => 'SSL Cert',
            'price' => 100,
            'provisioning_module' => 'ssl',
            'product_type' => 'ssl_certificate',
        ]);

        if ($moduleConfig !== []) {
            ProductModule::create([
                'product_id' => $product->id,
                'module_slug' => 'ssl',
                'enabled' => true,
                'config' => $moduleConfig,
            ]);
        }

        $order = Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-SSL-'.random_int(10000, 99999),
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'domain_name' => 'example.test',
            'status' => Order::STATUS_PENDING,
        ]);

        $orders = app(OrderService::class);
        $orders->markPaid($order);

        return $orders->advanceAfterPayment($order);
    }

    /** @param list<string> $permissions */
    private function actingAsProductAdmin(array $permissions = ['products.view', 'products.create', 'products.edit']): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $ids = [];

        foreach ($permissions as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }

        $role->permissions()->sync($ids);
        $user->assignRole('admin');
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'SSL Plan',
            'billing_cycle' => 'monthly',
            'payment_type' => 'recurring',
            'provisioning_module' => 'manual',
            'product_type' => 'other',
            'status' => 'active',
            'gst_type' => 'standard',
            'quantity_behaviour' => 'multiple_services',
            'pricing' => ['monthly' => ['price' => '499.00', 'setup_fee' => '0']],
        ], $overrides);
    }
}
