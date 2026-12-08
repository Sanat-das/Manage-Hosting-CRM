<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Integrations\Capabilities\ConsoleProvider;
use App\Contracts\Integrations\Capabilities\GuestPasswordReset;
use App\Contracts\Integrations\Capabilities\Restartable;
use App\Contracts\Integrations\Capabilities\VmStatusProvider;
use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductModule;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Modules\Cpanel\Cpanel;
use App\Modules\HyperV\HyperV;
use App\Modules\Plesk\Plesk;
use App\Modules\Proxmox\Proxmox;
use App\Modules\Virtualizor\Virtualizor;
use App\Services\Provisioning\ServiceControlsDescriptor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Optional capability interfaces are declared by the modules that implement
 * them, not inferred from method names. These assertions pin both the concrete
 * implements lists and the user-visible consequence: a panel account that
 * cannot own a VM gets the neutral notice, while a compute module keeps the
 * "create one" wording.
 */
final class ServiceConsoleCapabilityTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<class-string> */
    private const CAPABILITIES = [
        Restartable::class,
        GuestPasswordReset::class,
        VmStatusProvider::class,
        ConsoleProvider::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_compute_modules_declare_all_four_capabilities_and_their_console_routes(): void
    {
        foreach ([HyperV::class, Proxmox::class] as $class) {
            $implements = array_values(class_implements($class) ?: []);

            foreach (self::CAPABILITIES as $interface) {
                $this->assertContains($interface, $implements, "{$class} must declare {$interface}.");
            }
        }

        $this->assertSame('admin.rdp-console.vmConsole', app(HyperV::class)->consoleRoute());
        $this->assertSame('admin.rdp-console.pveConsole', app(Proxmox::class)->consoleRoute());
    }

    public function test_virtualizor_declares_only_restart_and_vm_status(): void
    {
        $implements = array_values(class_implements(Virtualizor::class) ?: []);

        $this->assertContains(Restartable::class, $implements);
        $this->assertContains(VmStatusProvider::class, $implements);
        $this->assertNotContains(GuestPasswordReset::class, $implements);
        $this->assertNotContains(ConsoleProvider::class, $implements);
        $this->assertFalse(method_exists(app(Virtualizor::class), 'consoleRoute'));
    }

    public function test_panel_modules_declare_none_of_the_four_capabilities(): void
    {
        foreach ([Cpanel::class, Plesk::class] as $class) {
            $implements = array_values(class_implements($class) ?: []);

            foreach (self::CAPABILITIES as $interface) {
                $this->assertNotContains($interface, $implements, "{$class} must not declare {$interface}.");
            }
            $this->assertFalse(method_exists(app($class), 'consoleRoute'));
        }
    }

    public function test_descriptor_capability_matrix_matches_the_declared_interfaces(): void
    {
        Http::fake();
        $descriptor = app(ServiceControlsDescriptor::class);

        foreach (['hyperv', 'proxmox'] as $slug) {
            $capabilities = $descriptor->describe($this->accountForSlug($slug), null)['capabilities'];

            $this->assertTrue($capabilities['provisioning'], $slug);
            $this->assertTrue($capabilities['restart'], $slug);
            $this->assertTrue($capabilities['password_reset'], $slug);
            $this->assertTrue($capabilities['vm_state'], $slug);
            $this->assertTrue($capabilities['templates'], $slug);
            // The route is not registered in this test, so the console cannot
            // be available even though the driver declares it.
            $this->assertFalse($capabilities['console'], $slug);
        }

        $virtualizor = $descriptor->describe($this->accountForSlug('virtualizor'), null)['capabilities'];
        $this->assertTrue($virtualizor['restart']);
        $this->assertTrue($virtualizor['vm_state']);
        $this->assertFalse($virtualizor['password_reset']);
        $this->assertFalse($virtualizor['console']);
        // Virtualizor keeps its OS template catalog — templates are not one
        // of the four interfaces, so they survive the capability change.
        $this->assertTrue($virtualizor['templates']);

        foreach (['plesk', 'cpanel'] as $slug) {
            $result = $descriptor->describe($this->accountForSlug($slug), null);
            $capabilities = $result['capabilities'];

            $this->assertTrue($capabilities['provisioning'], $slug);
            $this->assertFalse($capabilities['restart'], $slug);
            $this->assertFalse($capabilities['password_reset'], $slug);
            $this->assertFalse($capabilities['vm_state'], $slug);
            $this->assertFalse($capabilities['templates'], $slug);
            $this->assertFalse($capabilities['console'], $slug);

            $unavailable = [];
            foreach ($result['machine']['unavailable'] as $verb) {
                $unavailable[$verb['verb']] = $verb['reason'];
            }
            $this->assertSame('This module does not declare restart.', $unavailable['restart'], $slug);
            $this->assertSame('This module does not declare guest password reset.', $unavailable['reset_password'], $slug);
            $this->assertSame('This module does not declare VM provisioning.', $unavailable['create'], $slug);
        }
    }

    public function test_non_compute_account_renders_no_vm_machine_actions_or_vm_notice(): void
    {
        Http::fake();
        $account = $this->accountForSlug('cpanel');

        $html = $this->actingAsAdminWith(['hosting.view', 'hosting.edit'])
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-service-controls', $html);
        // With no service the "No linked Service Instance." empty state is
        // the whole story; the VM notice would only repeat it.
        $this->assertStringNotContainsString('This service does not have a virtual machine.', $html);
        $this->assertStringNotContainsString('No VM exists on the host yet', $html);
        // Every machine verb is disclosed as unavailable; none is an enabled
        // trigger that could act on a VM this service cannot own.
        $this->assertStringNotContainsString('data-sc-action=', $html);
    }

    public function test_non_compute_polling_endpoint_returns_the_same_neutral_notice(): void
    {
        Http::fake();
        $account = $this->accountForSlug('cpanel');

        $json = $this->actingAsAdminWith(['hosting.view'])
            ->getJson(route('admin.hosting.vm-status', $account))
            ->assertOk()
            ->json();

        $this->assertFalse($json['vm']['exists']);
        $this->assertSame('This service does not have a virtual machine.', $json['notice']['text']);
        $this->assertNull($json['notice']['severity']);
        $this->assertStringNotContainsString('No VM exists on the host yet', (string) json_encode($json));
        $this->assertFalse($json['can']['restart']);
        $this->assertFalse($json['can']['reset_password']);
    }

    public function test_compute_account_keeps_the_vm_absent_notice(): void
    {
        Http::fake();
        $account = $this->accountForSlug('hyperv');

        $json = $this->actingAsAdminWith(['hosting.view'])
            ->getJson(route('admin.hosting.vm-status', $account))
            ->assertOk()
            ->json();

        $this->assertSame('No VM exists on the host yet — create one to get started.', $json['notice']['text']);
        $this->assertSame('info', $json['notice']['severity']);
    }

    public function test_shared_hosting_on_a_compute_server_keeps_the_panel_profile(): void
    {
        Http::fake();
        $account = $this->accountForSlug('cpanel', $this->computeServer('proxmox'));

        $result = app(ServiceControlsDescriptor::class)->describe($account, null);

        // The sold module wins over the server's type: no VM tools leak in.
        $this->assertSame('cpanel', $result['slug']);
        $this->assertFalse($result['capabilities']['vm_state']);
        $this->assertFalse($result['capabilities']['templates']);
        $this->assertSame([], $result['machine']['enabled']);

        $html = $this->actingAsAdminWith(['hosting.view', 'hosting.edit'])
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Machine actions', $html);
        $this->assertStringNotContainsString('Create VM', $html);
        $this->assertStringNotContainsString('No VM exists on the host yet', $html);
    }

    public function test_manual_product_still_resolves_vm_tools_from_its_enabled_link(): void
    {
        Http::fake();
        $account = $this->accountForSlug('manual');

        ProductModule::create([
            'product_id' => $account->product_id,
            'module_slug' => 'hyperv',
            'enabled' => true,
            'config' => [],
        ]);

        $result = app(ServiceControlsDescriptor::class)->describe($account->fresh(), null);

        $this->assertSame('hyperv', $result['slug']);
        $this->assertTrue($result['capabilities']['vm_state']);
        $this->assertTrue($result['capabilities']['restart']);
    }

    public function test_panel_module_offers_its_control_panel_link(): void
    {
        Http::fake();
        $account = $this->accountForSlug('cpanel', $this->computeServer('cpanel'));

        $result = app(ServiceControlsDescriptor::class)->describe($account, null);

        $this->assertTrue($result['tools']['panel']['available']);
        $this->assertSame('WHM', $result['tools']['panel']['label']);
        $this->assertStringStartsWith('https://', (string) $result['tools']['panel']['url']);
        $this->assertStringEndsWith(':2087', (string) $result['tools']['panel']['url']);

        $html = $this->actingAsAdminWith(['hosting.view', 'hosting.edit'])
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Open WHM', $html);

        // Compute modules have no panel UI to open.
        $vm = app(ServiceControlsDescriptor::class)->describe($this->accountForSlug('hyperv'), null);
        $this->assertFalse($vm['tools']['panel']['available']);
    }

    public function test_hosting_form_flags_a_server_type_mismatch(): void
    {
        Http::fake();
        $account = $this->accountForSlug('cpanel', $this->computeServer('proxmox'));
        $this->actingAsAdminWith(['hosting.view', 'hosting.edit', 'hosting.create']);

        $this->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee('data-server-type-warning', false)
            ->assertSee('data-server-type="proxmox"', false)
            ->assertSee('data-module="cpanel"', false);

        $this->get(route('admin.hosting.create'))
            ->assertOk()
            ->assertSee('data-server-type-warning', false);
    }

    // ─────────────────────────── helpers ───────────────────────────

    /** A panel/compute account with the module linked, optionally on a server, no VM. */
    private function accountForSlug(string $slug, ?Server $server = null): HostingAccount
    {
        $group = ProductGroup::firstOrCreate(
            ['slug' => 'shared-hosting'],
            ['name' => 'Shared Hosting', 'status' => 'active', 'is_hosting' => true],
        );
        $product = Product::create([
            'name' => 'Capability plan '.$slug.' '.Str::lower(Str::random(6)),
            'price' => 50,
            'product_group_id' => $group->id,
            'provisioning_module' => $slug,
        ]);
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

        return HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'server_id' => $server?->id,
            'host_name' => 'cap-'.$slug.'-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ])->fresh();
    }

    private function computeServer(string $type = 'proxmox'): Server
    {
        return Server::create([
            'name' => 'cap-'.$type.'-'.Str::lower(Str::random(4)),
            'ip_address' => '10.0.0.'.random_int(10, 250),
            'server_type' => $type,
            'max_accounts' => 0,
            'status' => 'active',
        ]);
    }

    private function actingAsAdminWith(array $permissionNames): self
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $ids = [];
        foreach ($permissionNames as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }
        $role->permissions()->sync($ids);
        $user->assignRole('admin');

        return $this->actingAs($user);
    }
}
