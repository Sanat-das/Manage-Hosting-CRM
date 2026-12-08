<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\PanelAccount;
use App\Models\Product;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Modules\ModuleManager;
use App\Services\Provisioning\ProvisioningAttempt;
use App\Services\Provisioning\ProvisioningDispatcher;
use App\Services\Provisioning\ServiceInstanceAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Service-level parity for the logic extracted out of
 * Admin\ServiceInstanceController. The assertions mirror ServiceMoveTest and
 * ServiceProvisionStatusTest; those tests exercise the same behaviour through
 * HTTP entry points that a later task rewrites onto the Hosting Account page.
 */
final class ServiceInstanceAdminServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    private function adminService(): ServiceInstanceAdminService
    {
        return app(ServiceInstanceAdminService::class);
    }

    private function server(string $name, string $type = 'proxmox', string $status = 'active'): Server
    {
        return Server::create([
            'name' => $name,
            'ip_address' => '10.0.0.'.random_int(10, 250),
            'server_type' => $type,
            'max_accounts' => 0,
            'status' => $status,
        ]);
    }

    private function service(?Server $server, array $overrides = []): ServiceInstance
    {
        $customer = Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);

        return ServiceInstance::create(array_merge([
            'customer_id' => $customer->id,
            'server_id' => $server?->id,
            'service_tag' => 'SVC-'.random_int(100000, 999999),
            'username' => 'ord'.random_int(1, 999),
            'provisioning_method' => 'proxmox',
            'status' => 'pending',
            'provision_status' => 'pending',
        ], $overrides));
    }

    private function probeableServer(string $name): Server
    {
        $server = $this->server($name);
        $server->update([
            'api_username' => 'root@pam!probe',
            'api_password_encrypted' => 'TOKEN-SECRET',
            'connection_meta' => ['port' => 8006, 'auth_type' => 'token', 'verify_tls' => false],
        ]);

        return $server->fresh();
    }

    private function machineBackedService(Server $server, array $overrides = []): ServiceInstance
    {
        $service = $this->service($server, $overrides);

        PanelAccount::create([
            'service_instance_id' => $service->id,
            'server_id' => $server->id,
            'panel' => 'proxmox',
            'username' => 'acme',
            'external_id' => '901',
            'status' => PanelAccount::STATUS_ACTIVE,
            'meta' => ['meta' => ['node' => 'probe-node']],
        ]);

        return $service;
    }

    // ───────────────────────────── move: happy path ─────────────────────────────

    public function test_an_unprovisioned_service_is_moved_and_the_move_is_audited(): void
    {
        $from = $this->server('old-pve');
        $to = $this->server('new-pve');
        $service = $this->service($from);

        $result = $this->adminService()->move($service, $to->id, false);

        $this->assertTrue($result['success']);
        $this->assertSame('show', $result['redirect']);
        $this->assertStringContainsString('moved from "old-pve" to "new-pve"', $result['message']);
        $this->assertSame($to->id, $service->fresh()->server_id);

        $audit = AuditLog::where('action', 'service.moved')->sole();
        $this->assertSame('service_instance', $audit->entity_type);
        $this->assertSame($service->id, $audit->entity_id);
        $this->assertNotNull($audit->created_at);

        $details = json_decode((string) $audit->details, true);
        $this->assertSame($from->id, $details['from_server_id']);
        $this->assertSame($to->id, $details['to_server_id']);
        $this->assertFalse($details['machine_acknowledged']);
    }

    public function test_moving_a_service_away_releases_the_old_server(): void
    {
        $old = $this->server('doomed-pve');
        $new = $this->server('replacement-pve');
        $service = $this->service($old);

        $this->assertTrue($this->adminService()->move($service, $new->id, false)['success']);

        $this->assertSame(0, ServiceInstance::where('server_id', $old->id)->count());
        $this->assertSame($new->id, $service->fresh()->server_id);
    }

    // ───────────────────────────── move: guards ─────────────────────────────

    public function test_a_verified_present_machine_requires_the_explicit_confirmation(): void
    {
        $from = $this->probeableServer('old-pve');
        $to = $this->server('new-pve');
        $service = $this->machineBackedService($from, ['status' => 'active']);

        Http::fake([
            '*/api2/json/nodes/probe-node/qemu/901/status/current' => Http::response(['data' => ['status' => 'running']]),
        ]);

        $result = $this->adminService()->move($service, $to->id, false);

        $this->assertFalse($result['success']);
        $this->assertSame('back', $result['redirect']);
        $this->assertStringContainsString('already has a machine', $result['message']);
        $this->assertSame($from->id, $service->fresh()->server_id);
    }

    public function test_a_verified_absent_machine_moves_without_the_confirmation_and_says_so(): void
    {
        $from = $this->probeableServer('old-pve');
        $to = $this->server('new-pve');
        $service = $this->machineBackedService($from, ['status' => 'active']);

        Http::fake([
            '*/api2/json/nodes/probe-node/qemu/901/status/current' => Http::response([
                'message' => "Configuration file 'nodes/probe-node/qemu-server/901.conf' does not exist",
            ], 500),
        ]);

        $result = $this->adminService()->move($service, $to->id, false);

        $this->assertTrue($result['success']);
        $this->assertSame($to->id, $service->fresh()->server_id);
        $this->assertStringContainsString('no longer exists on the host', $result['message']);

        $details = json_decode((string) AuditLog::where('action', 'service.moved')->sole()->details, true);
        $this->assertSame('absent', $details['machine_state']);
        $this->assertFalse($details['machine_acknowledged']);
    }

    public function test_an_unverifiable_machine_still_requires_the_confirmation(): void
    {
        $from = $this->probeableServer('old-pve');
        $to = $this->server('new-pve');
        $service = $this->machineBackedService($from, ['status' => 'active']);

        Http::fake(fn () => throw new ConnectionException('host unreachable'));

        $result = $this->adminService()->move($service, $to->id, false);
        $this->assertFalse($result['success']);
        $this->assertSame($from->id, $service->fresh()->server_id);

        // With the acknowledgement it goes through, and the audit records the doubt.
        $result = $this->adminService()->move($service, $to->id, true);
        $this->assertTrue($result['success']);

        $details = json_decode((string) AuditLog::where('action', 'service.moved')->sole()->details, true);
        $this->assertSame('unknown', $details['machine_state']);
    }

    public function test_a_machine_that_cannot_be_probed_at_all_requires_the_confirmation(): void
    {
        $from = $this->server('old-pve');
        $to = $this->server('new-pve');
        // external_id only — no panel account to probe.
        $service = $this->service($from, ['external_id' => '901', 'status' => 'active']);

        $result = $this->adminService()->move($service, $to->id, false);

        $this->assertFalse($result['success']);
        $this->assertSame($from->id, $service->fresh()->server_id);
    }

    public function test_a_confirmed_move_of_a_present_machine_is_flagged_in_the_audit(): void
    {
        $from = $this->probeableServer('old-pve');
        $to = $this->server('new-pve');
        $service = $this->machineBackedService($from, ['status' => 'active']);

        Http::fake([
            '*/api2/json/nodes/probe-node/qemu/901/status/current' => Http::response(['data' => ['status' => 'running']]),
        ]);

        $result = $this->adminService()->move($service, $to->id, true);

        $this->assertTrue($result['success']);
        $this->assertSame($to->id, $service->fresh()->server_id);

        $details = json_decode((string) AuditLog::where('action', 'service.moved')->sole()->details, true);
        $this->assertSame('present', $details['machine_state']);
        $this->assertTrue($details['machine_acknowledged']);
    }

    public function test_a_service_cannot_be_moved_to_the_server_it_is_already_on(): void
    {
        $server = $this->server('pve-1');
        $service = $this->service($server);

        $result = $this->adminService()->move($service, $server->id, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('already on', $result['message']);
        $this->assertSame($server->id, $service->fresh()->server_id);
        $this->assertSame(0, AuditLog::where('action', 'service.moved')->count());
    }

    public function test_a_proxmox_service_cannot_be_moved_onto_a_hyperv_server(): void
    {
        $from = $this->server('old-pve');
        $hyperv = $this->server('hv-1', 'hyperv');
        $service = $this->service($from);

        $result = $this->adminService()->move($service, $hyperv->id, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('cannot live on a hyperv server', $result['message']);
        $this->assertSame($from->id, $service->fresh()->server_id);
    }

    public function test_a_plugin_server_type_is_constrained_by_the_registry(): void
    {
        $this->partialMock(ModuleManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('serverTypeOptions')->andReturn([
                ['value' => 'plugin-host', 'label' => 'Plugin Host', 'group' => 'virtualization', 'description' => '', 'slug' => 'plugin-host'],
            ]);
        });

        $from = $this->server('old-plugin', 'plugin-host');
        $mismatch = $this->server('new-pve', 'proxmox');
        $match = $this->server('new-plugin', 'plugin-host');
        $service = $this->service($from, ['provisioning_method' => 'plugin-host']);

        $blocked = $this->adminService()->move($service, $mismatch->id, false);

        $this->assertFalse($blocked['success'], 'A plugin server type must be constrained like a builtin one.');
        $this->assertStringContainsString('cannot live on a proxmox server', $blocked['message']);
        $this->assertSame($from->id, $service->fresh()->server_id);

        $allowed = $this->adminService()->move($service, $match->id, false);

        $this->assertTrue($allowed['success']);
        $this->assertSame($match->id, $service->fresh()->server_id);
    }

    public function test_a_service_cannot_be_moved_onto_an_inactive_server(): void
    {
        $from = $this->server('old-pve');
        $inactive = $this->server('idle-pve', 'proxmox', 'inactive');
        $service = $this->service($from);

        $result = $this->adminService()->move($service, $inactive->id, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('is not active', $result['message']);
        $this->assertSame($from->id, $service->fresh()->server_id);
    }

    public function test_a_terminated_service_cannot_be_moved(): void
    {
        $from = $this->server('old-pve');
        $to = $this->server('new-pve');
        $service = $this->service($from, ['status' => 'terminated']);

        $result = $this->adminService()->move($service, $to->id, false);

        $this->assertFalse($result['success']);
        $this->assertSame($from->id, $service->fresh()->server_id);
    }

    // ───────────────────────────── move: hosting-account consistency (Q5) ─────────────────────────────

    public function test_move_repoints_the_matching_hosting_account_without_creating_one(): void
    {
        $from = $this->server('old-pve');
        $to = $this->server('new-pve');
        $orderId = random_int(100000, 999999);
        $account = HostingAccount::create([
            'customer_id' => Customer::create([
                'user_id' => User::factory()->create()->id,
                'status' => 'active',
            ])->id,
            'product_id' => Product::create(['name' => 'Hosting', 'price' => 50])->id,
            'order_id' => $orderId,
            'server_id' => $from->id,
            'username' => 'acct',
        ]);
        $service = $this->service($from, ['order_id' => $orderId]);
        $accountsBefore = HostingAccount::count();
        $servicesBefore = ServiceInstance::count();

        $result = $this->adminService()->move($service, $to->id, false);

        $this->assertTrue($result['success']);
        $this->assertSame($to->id, $service->fresh()->server_id);
        $this->assertSame($to->id, $account->fresh()->server_id);
        // A GET/move never creates a ServiceInstance or HostingAccount.
        $this->assertSame($accountsBefore, HostingAccount::count());
        $this->assertSame($servicesBefore, ServiceInstance::count());
    }

    // ───────────────────────────── manual status (from ServiceProvisionStatusTest) ─────────────────────────────

    public function test_update_status_persists_status_and_provision_status(): void
    {
        $service = $this->service(null);

        $this->adminService()->updateStatus($service, [
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);

        $fresh = $service->fresh();
        $this->assertSame('provisioned', $fresh->provision_status);
        $this->assertSame('active', $fresh->status);
    }

    public function test_update_rules_reject_an_invalid_provision_status(): void
    {
        $validator = Validator::make(
            ['provision_status' => 'nonsense'],
            ServiceInstanceAdminService::updateRules(),
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('provision_status', $validator->errors()->toArray());
    }

    public function test_update_rules_accept_every_provision_status(): void
    {
        foreach (ServiceInstance::PROVISION_STATUSES as $value) {
            $this->assertTrue(
                Validator::make(['provision_status' => $value], ServiceInstanceAdminService::updateRules())->passes(),
                "Provision status [{$value}] must be accepted.",
            );
        }

        $service = $this->service(null);
        $this->adminService()->updateStatus($service, ['provision_status' => 'provisioned']);
        $this->assertSame('provisioned', $service->fresh()->provision_status);
    }

    // ───────────────────────────── lifecycle: module-first invariant ─────────────────────────────

    public function test_provision_without_an_owning_module_fails_without_activating_the_service(): void
    {
        // No order, no panel account, no server — nothing can own the module.
        $service = $this->service(null);

        $result = $this->adminService()->provision($service);

        $this->assertFalse($result['success']);
        $this->assertSame('show', $result['redirect']);
        $this->assertSame(
            'No provisioning module owns this service (no order, panel record, or server module).',
            $result['message'],
        );
        $this->assertSame('pending', $service->fresh()->status);
        $this->assertSame('failed', $service->fresh()->provision_status);
    }

    public function test_provision_flips_local_status_only_after_the_module_succeeds(): void
    {
        $product = Product::create(['name' => 'Hosting', 'price' => 50]);
        $customer = Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-'.date('Y').'-00001',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'status' => Order::STATUS_PENDING,
        ]);

        $dispatcher = $this->mock(ProvisioningDispatcher::class);
        $dispatcher->shouldReceive('run')->once()->andReturn(ProvisioningAttempt::provisioned('ok', null));

        $service = $this->service(null, ['order_id' => $order->id]);
        $result = $this->adminService()->provision($service);

        $this->assertTrue($result['success']);
        $this->assertSame('Service provisioned (module synced).', $result['message']);
        $this->assertSame('active', $service->fresh()->status);
        $this->assertSame('provisioned', $service->fresh()->provision_status);
    }
}
