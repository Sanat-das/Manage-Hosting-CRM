<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\PanelAccount;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProvisioningEvent;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Modules\HyperV\HyperV;
use App\Modules\Plesk\Plesk;
use App\Modules\Proxmox\Proxmox;
use App\Modules\Virtualizor\Virtualizor;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Modules\ModuleManager;
use App\Services\Provisioning\ServiceControlsDescriptor;
use App\Services\Provisioning\VmStatusPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * The descriptor is the single source of UI capability truth. These tests pin
 * the frozen array shape, the per-driver capability matrix, the exact refusal
 * copy and the read-only / fail-closed edge cases from the plan's section 6.
 *
 * VmStatusPresenter is final, so it is exercised as a real object; its live
 * VM state is supplied through the presenter's own short-TTL cache key rather
 * than with an HTTP host (the cache hit avoids any outbound call).
 */
final class ServiceControlsDescriptorTest extends TestCase
{
    use RefreshDatabase;

    private const VM_ID = '11111111-2222-3333-4444-555555555555';

    public function test_hyperv_exposes_full_capabilities_and_every_machine_verb(): void
    {
        $descriptor = $this->descriptorFor(app(HyperV::class));
        $this->registerConsoleRoute('admin.rdp-console.vmConsole');

        [$runningAccount] = $this->hostingWith('hyperv', withVm: true, vmState: 'Running');
        [$offAccount] = $this->hostingWith('hyperv', withVm: true, vmState: 'Off');
        [$emptyAccount] = $this->hostingWith('hyperv');

        $running = $descriptor->describe($runningAccount, null);
        $off = $descriptor->describe($offAccount, null);
        $empty = $descriptor->describe($emptyAccount, null);

        $this->assertSame('hyperv', $running['slug']);
        $this->assertTrue($running['hasModule']);

        $capabilities = $running['capabilities'];
        $this->assertTrue($capabilities['provisioning']);
        $this->assertTrue($capabilities['restart']);
        $this->assertTrue($capabilities['password_reset']);
        $this->assertTrue($capabilities['vm_state']);
        $this->assertTrue($capabilities['templates']);
        $this->assertTrue($capabilities['console']);
        $this->assertSame('admin.rdp-console.vmConsole', $running['tools']['console']['route']);

        $enabled = array_values(array_unique(array_merge(
            array_column($running['machine']['enabled'], 'verb'),
            array_column($off['machine']['enabled'], 'verb'),
            array_column($empty['machine']['enabled'], 'verb'),
        )));
        $this->assertEqualsCanonicalizing(
            ['create', 'start', 'stop', 'restart', 'delete', 'reset_password', 'credentials'],
            $enabled,
            'Across the VM states every supported Hyper-V machine verb must be reachable.'
        );

        $runningEnabled = array_column($running['machine']['enabled'], 'verb');
        $this->assertContains('stop', $runningEnabled);
        $this->assertContains('restart', $runningEnabled);
        $this->assertContains('reset_password', $runningEnabled);
        $this->assertContains('create', array_column($empty['machine']['enabled'], 'verb'));
        $this->assertContains('start', array_column($off['machine']['enabled'], 'verb'));
        $this->assertContains('delete', array_column($off['machine']['enabled'], 'verb'));
    }

    public function test_hyperv_console_reflects_route_and_live_vm_gates(): void
    {
        $this->registerConsoleRoute('admin.rdp-console.vmConsole');
        config()->set('rdp-console.secret', str_repeat('s', 32));
        $descriptor = $this->descriptorFor(app(HyperV::class));

        [$withVm] = $this->hostingWith('hyperv', withVm: true, vmState: 'Running');
        [$withoutVm] = $this->hostingWith('hyperv');

        $ready = $descriptor->describe($withVm, null)['tools']['console'];
        $this->assertTrue($ready['available']);
        $this->assertSame('admin.rdp-console.vmConsole', $ready['route']);
        $this->assertNull($ready['reason']);

        $noVm = $descriptor->describe($withoutVm, null)['tools']['console'];
        $this->assertFalse($noVm['available']);
        $this->assertSame('admin.rdp-console.vmConsole', $noVm['route']);
        $this->assertSame('No VM exists on the host yet — create one first.', $noVm['reason']);
    }

    public function test_console_is_unavailable_when_the_route_is_absent(): void
    {
        $descriptor = $this->descriptorFor(app(HyperV::class));
        [$account] = $this->hostingWith('hyperv', withVm: true, vmState: 'Running');

        $console = $descriptor->describe($account, null)['tools']['console'];

        $this->assertFalse($console['available']);
        $this->assertNull($console['route']);
        $this->assertSame(
            'The VM console is unavailable — the rdp-console module is not active.',
            $console['reason']
        );
    }

    public function test_proxmox_exposes_the_same_four_capabilities_as_hyperv(): void
    {
        $this->registerConsoleRoute('admin.rdp-console.pveConsole');
        config()->set('rdp-console.secret', str_repeat('s', 32));
        $descriptor = $this->descriptorFor(app(Proxmox::class));
        [$account] = $this->hostingWith('proxmox', withVm: true, vmState: 'Running');
        $account->server->update(['api_key' => 'token-secret']);

        $result = $descriptor->describe($account->fresh(), null);

        $this->assertSame('proxmox', $result['slug']);
        $this->assertTrue($result['hasModule']);
        $this->assertTrue($result['capabilities']['provisioning']);
        $this->assertTrue($result['capabilities']['restart']);
        $this->assertTrue($result['capabilities']['password_reset']);
        $this->assertTrue($result['capabilities']['vm_state']);
        $this->assertTrue($result['capabilities']['templates']);
        $this->assertTrue($result['capabilities']['console']);
        $this->assertSame('admin.rdp-console.pveConsole', $result['tools']['console']['route']);
        $this->assertNull($result['tools']['console']['reason']);
    }

    public function test_proxmox_console_secret_gate_reports_its_reason(): void
    {
        $this->registerConsoleRoute('admin.rdp-console.pveConsole');
        config()->set('rdp-console.secret', 'too-short');
        $descriptor = $this->descriptorFor(app(Proxmox::class));
        [$account] = $this->hostingWith('proxmox', withVm: true, vmState: 'Running');

        $console = $descriptor->describe($account, null)['tools']['console'];

        $this->assertFalse($console['available']);
        $this->assertSame('admin.rdp-console.pveConsole', $console['route']);
        $this->assertSame('The console gateway is not configured — set GUACAMOLE_SECRET.', $console['reason']);
    }

    public function test_virtualizor_has_no_password_reset_but_keeps_restart_and_vm_state(): void
    {
        $descriptor = $this->descriptorFor(app(Virtualizor::class));
        [$account] = $this->hostingWith('virtualizor', withVm: true, vmState: 'Running');

        $result = $descriptor->describe($account, null);

        $this->assertTrue($result['hasModule']);
        $this->assertTrue($result['capabilities']['restart']);
        $this->assertTrue($result['capabilities']['vm_state']);
        $this->assertFalse($result['capabilities']['password_reset']);
        $this->assertFalse($result['capabilities']['console']);
        $this->assertSame('This module does not declare guest password reset.', $this->resetReason($result));

        $unavailable = $this->verbByVerb($result['machine']['unavailable']);
        $this->assertArrayHasKey('reset_password', $unavailable);
        $this->assertSame('This module does not declare guest password reset.', $unavailable['reset_password']['reason']);
        $this->assertArrayNotHasKey('reset_password', $this->verbByVerb($result['machine']['enabled']));
        $this->assertArrayHasKey('restart', $this->verbByVerb($result['machine']['enabled']));
        $this->assertFalse($result['tools']['reset_password']);
    }

    public function test_plesk_exposes_only_the_shared_verbs_and_no_console(): void
    {
        $descriptor = $this->descriptorFor(app(Plesk::class));
        [$account] = $this->hostingWith('plesk');

        $result = $descriptor->describe($account, null);

        $this->assertTrue($result['hasModule']);
        $this->assertTrue($result['capabilities']['provisioning']);
        $this->assertFalse($result['capabilities']['restart']);
        $this->assertFalse($result['capabilities']['password_reset']);
        $this->assertFalse($result['capabilities']['vm_state']);
        $this->assertFalse($result['capabilities']['templates']);
        $this->assertFalse($result['capabilities']['console']);
        $this->assertFalse($result['tools']['console']['available']);

        $unavailable = $this->verbByVerb($result['machine']['unavailable']);
        $this->assertSame('This module does not declare restart.', $unavailable['restart']['reason']);
        $this->assertSame('This module does not declare guest password reset.', $unavailable['reset_password']['reason']);
    }

    public function test_no_module_returns_the_closed_shape_without_throwing(): void
    {
        $descriptor = $this->descriptorFor(null);
        $account = HostingAccount::create([
            'customer_id' => Customer::create([
                'user_id' => User::factory()->create()->id,
                'status' => 'active',
            ])->id,
            'product_id' => Product::create(['name' => 'Hosting '.uniqid(), 'price' => 50])->id,
            'status' => 'active',
        ]);

        $result = $descriptor->describe($account->fresh(), null);

        $this->assertFalse($result['hasModule']);
        $this->assertSame([], $result['machine']['enabled']);
        $this->assertSame([], $result['machine']['unavailable']);
        $this->assertFalse($result['capabilities']['provisioning']);
        $this->assertFalse($result['tools']['reset_password']);
    }

    public function test_throwing_driver_is_fail_closed(): void
    {
        $registry = $this->mock(IntegrationRegistry::class);
        $registry->shouldIgnoreMissing();
        $registry->shouldReceive('nameFor')->andReturn('Broken module');
        $registry->shouldReceive('has')->andReturn(true);
        $registry->shouldReceive('instanceFor')->andThrow(new RuntimeException('driver exploded'));

        $modules = $this->mock(ModuleManager::class);
        $modules->shouldIgnoreMissing();
        $modules->shouldReceive('find')->andReturn(null);
        $modules->shouldReceive('capabilityInstance')->andThrow(new RuntimeException('driver exploded'));

        $descriptor = new ServiceControlsDescriptor($registry, $modules, app(VmStatusPresenter::class));
        [$account] = $this->hostingWith('hyperv');

        $result = $descriptor->describe($account, null);

        $this->assertFalse($result['hasModule']);
        $this->assertSame([], $result['machine']['enabled']);
        $this->assertSame([], $result['machine']['unavailable']);
        $this->assertSame('Broken module', $result['name']);
        $this->assertSame([
            'provisioning' => false,
            'restart' => false,
            'password_reset' => false,
            'vm_state' => false,
            'templates' => false,
            'console' => false,
        ], $result['capabilities']);
    }

    public function test_null_service_is_read_only_and_omits_service_state(): void
    {
        $descriptor = $this->descriptorFor(app(HyperV::class));
        [$account] = $this->hostingWith('hyperv', withVm: true, vmState: 'Running');

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $result = $descriptor->describe($account, null);
        } finally {
            DB::disableQueryLog();
        }

        $writes = array_values(array_filter(
            DB::getQueryLog(),
            static fn (array $query): bool => (bool) preg_match(
                '/^\s*(insert|update|delete|replace|truncate|create|drop|alter)\b/i',
                $query['query']
            )
        ));
        $this->assertSame([], $writes, 'describe() must never write to the database.');

        foreach (DB::getQueryLog() as $query) {
            if (stripos($query['query'], 'service_instances') !== false) {
                $this->assertStringContainsString(
                    'deleted_at',
                    $query['query'],
                    'describe() must never read soft-deleted ServiceInstances.'
                );
            }
        }

        $this->assertNull($result['state']['service']);
        foreach (['provision', 'suspend', 'unsuspend', 'terminate'] as $verb) {
            $this->assertFalse($result['danger'][$verb]);
        }
    }

    public function test_describe_matches_the_frozen_array_shape(): void
    {
        $descriptor = $this->descriptorFor(app(HyperV::class));
        [$account, $service] = $this->hostingWith('hyperv', withVm: true, vmState: 'Running');
        ProvisioningEvent::create([
            'hosting_account_id' => $account->id,
            'event_type' => 'restart',
            'status' => 'running',
            'event_status' => 'running',
            'payload' => ['module' => 'hyperv', 'action' => 'restart', 'stage' => 'restarting'],
        ]);

        $result = $descriptor->describe($account, $service);

        $this->assertEqualsCanonicalizing([
            'slug', 'name', 'hasModule', 'state', 'machine',
            'account_settings', 'danger', 'tools', 'capabilities',
        ], array_keys($result));
        $this->assertEqualsCanonicalizing([
            'service', 'account', 'vm', 'action', 'notice', 'credentials',
        ], array_keys($result['state']));
        $this->assertEqualsCanonicalizing([
            'id', 'status', 'provision_status', 'server_name',
        ], array_keys($result['state']['service']));
        $this->assertEqualsCanonicalizing(['status'], array_keys($result['state']['account']));
        $this->assertEqualsCanonicalizing([
            'exists', 'state', 'label', 'vm_id', 'probe_error',
        ], array_keys($result['state']['vm']));
        $this->assertNotNull($result['state']['action']);
        $this->assertEqualsCanonicalizing([
            'running', 'stage_label', 'progress', 'elapsed', 'status', 'message', 'error',
        ], array_keys($result['state']['action']));
        $this->assertEqualsCanonicalizing(['severity', 'text'], array_keys($result['state']['notice']));
        $this->assertEqualsCanonicalizing(['stored', 'username'], array_keys($result['state']['credentials']));

        $this->assertEqualsCanonicalizing([
            'enabled', 'unavailable', 'templates', 'template_key',
            'template_label', 'default_template', 'start_after_create_default',
        ], array_keys($result['machine']));
        $verbKeys = [
            'verb', 'label', 'tone', 'route', 'method', 'confirm', 'reason', 'fields',
        ];
        foreach (array_merge($result['machine']['enabled'], $result['machine']['unavailable']) as $verb) {
            $this->assertEqualsCanonicalizing($verbKeys, array_keys($verb));
        }
        foreach ($result['machine']['templates'] as $template) {
            $this->assertEqualsCanonicalizing(['id', 'label'], array_keys($template));
        }

        $this->assertEqualsCanonicalizing([
            'activate', 'suspend', 'unsuspend', 'change_package', 'change_password', 'restore', 'reasons',
        ], array_keys($result['account_settings']));
        $this->assertEqualsCanonicalizing([
            'provision', 'suspend', 'unsuspend', 'terminate', 'reasons',
        ], array_keys($result['danger']));
        $this->assertEqualsCanonicalizing(['console', 'credentials', 'reset_password', 'panel'], array_keys($result['tools']));
        $this->assertEqualsCanonicalizing(['available', 'route', 'reason'], array_keys($result['tools']['console']));
        $this->assertEqualsCanonicalizing(['stored', 'username'], array_keys($result['tools']['credentials']));
        $this->assertEqualsCanonicalizing([
            'provisioning', 'restart', 'password_reset', 'vm_state', 'templates', 'console',
        ], array_keys($result['capabilities']));

        $this->assertSame($result['state']['credentials'], $result['tools']['credentials']);
        foreach (array_merge($result['machine']['enabled'], $result['machine']['unavailable']) as $verb) {
            $this->assertNotContains($verb['verb'], ['provision', 'suspend', 'unsuspend', 'terminate']);
        }
    }

    // ─────────────────────────── helpers ───────────────────────────

    /**
     * The two injectable collaborators are mocked; the final presenter is real
     * and driven through the fixtures below. Binding the mocks in the container
     * also covers ComputeDriver::resolve(), which the presenter calls.
     */
    private function descriptorFor(?object $driver): ServiceControlsDescriptor
    {
        $registry = $this->mock(IntegrationRegistry::class);
        $registry->shouldIgnoreMissing();
        $registry->shouldReceive('has')->andReturn($driver !== null);
        $registry->shouldReceive('instanceFor')->andReturn($driver);
        $registry->shouldReceive('nameFor')->andReturn('Test Module');
        $registry->shouldReceive('decryptConfigFor')->andReturn(['fields' => []]);

        $modules = $this->mock(ModuleManager::class);
        $modules->shouldIgnoreMissing();
        $modules->shouldReceive('find')->andReturn(null);
        $modules->shouldReceive('capabilityInstance')->andReturn($driver);

        return new ServiceControlsDescriptor($registry, $modules, app(VmStatusPresenter::class));
    }

    /**
     * @return array{0: HostingAccount, 1: ?ServiceInstance}
     */
    private function hostingWith(
        string $slug,
        string $status = 'active',
        bool $withVm = false,
        string $vmState = 'Running'
    ): array {
        $server = Server::create([
            'name' => "srv-{$slug}-".Str::random(4),
            'ip_address' => '10.0.0.9',
            'server_type' => $slug,
            'api_url' => 'http://10.0.0.9:5985',
            'api_username' => 'admin',
            'api_password_encrypted' => 'SECRET',
            'max_accounts' => 0,
            'status' => 'active',
        ]);
        $product = Product::create(['name' => "Plan {$slug}", 'price' => 50, 'provisioning_module' => $slug]);
        ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => $slug,
            'enabled' => true,
            'config' => [],
        ]);
        $customer = Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
        $account = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'host_name' => 'host-'.Str::lower(Str::random(8)),
            'status' => $status,
        ]);

        if (! $withVm) {
            return [$account->fresh(), null];
        }

        $service = ServiceInstance::create([
            'customer_id' => $customer->id,
            'order_id' => null,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'service_tag' => 'HOST-'.$account->id,
            'username' => 'vmuser',
            'provisioning_method' => $slug,
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);
        PanelAccount::create([
            'service_instance_id' => $service->id,
            'server_id' => $server->id,
            'panel' => $slug,
            'username' => 'vmuser',
            'external_id' => self::VM_ID,
            'guest_username' => 'Administrator',
            'guest_password_encrypted' => 'guest-secret',
            'status' => PanelAccount::STATUS_ACTIVE,
        ]);

        // The presenter's cache hit returns this identity without contacting
        // the host; Http::fake() is a guard if the cache key ever drifts.
        Http::fake([
            '*' => Http::response([
                'exists' => true,
                'state' => $vmState,
                'name' => 'vm-test',
                'vmId' => self::VM_ID,
            ]),
        ]);
        Cache::put("{$slug}:vm-state:{$account->id}", [
            'exists' => true,
            'state' => $vmState,
            'name' => 'vm-test',
            'vmId' => self::VM_ID,
        ], 60);

        return [$account->fresh(), $service];
    }

    private function registerConsoleRoute(string $name): void
    {
        if (! Route::has($name)) {
            // The name must be supplied as a route attribute: a fluent
            // ->name() call after add() does not update the router's name list.
            Route::get('/_test/console/'.Str::random(8), [
                'as' => $name,
                'uses' => static fn () => 'ok',
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $verbs
     * @return array<string, array<string, mixed>>
     */
    private function verbByVerb(array $verbs): array
    {
        $keyed = [];
        foreach ($verbs as $verb) {
            $keyed[$verb['verb']] = $verb;
        }

        return $keyed;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function resetReason(array $result): ?string
    {
        $unavailable = $this->verbByVerb($result['machine']['unavailable']);

        return $unavailable['reset_password']['reason'] ?? null;
    }
}
