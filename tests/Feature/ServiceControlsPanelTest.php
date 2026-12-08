<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\IpAddress;
use App\Models\IpSubnet;
use App\Models\Module;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The unified Service controls panel on the Hosting EDIT Lifecycle tab: its
 * frozen root hooks, four sections, honest empty / unavailable states and the
 * unchanged permission boundary. The SHOW page keeps its module tool sections.
 */
final class ServiceControlsPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_lifecycle_tab_renders_four_sections_and_the_frozen_root_hooks(): void
    {
        Http::fake();
        [$account] = $this->accountWithModule('hyperv', withService: true);

        $html = $this->panelHtml($account);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $roots = $xpath->query('//*[@data-service-controls]');
        $this->assertSame(1, $roots->length);
        $root = $roots->item(0);
        foreach (['data-status-url', 'data-action-url', 'data-credentials-url', 'data-module-slug', 'data-confirm-expected'] as $attr) {
            $this->assertTrue($root->hasAttribute($attr), "Root must carry {$attr}");
        }
        $this->assertSame('hyperv', $root->getAttribute('data-module-slug'));
        $this->assertSame($account->host_domain, $root->getAttribute('data-confirm-expected'));
        $this->assertStringContainsString('vm-status', $root->getAttribute('data-status-url'));
        $this->assertStringContainsString('module-action', $root->getAttribute('data-action-url'));
        $this->assertStringContainsString('vm-credentials', $root->getAttribute('data-credentials-url'));

        foreach (['State', 'Machine actions', 'Account settings', 'Danger zone'] as $section) {
            $this->assertStringContainsString($section, $html);
        }
        $this->assertSame(1, $xpath->query('//*[@data-sc-state-pill]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@data-sc-action]')->length);
    }

    public function test_service_controls_render_in_the_persistent_console_rail_on_the_default_tab(): void
    {
        Http::fake();
        [$account] = $this->accountWithModule('hyperv', withService: true);

        $html = $this->actingAsAdminWith(['hosting.view', 'hosting.edit'])
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee('mh-service-console', false)
            ->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        // Exactly one control root, nested inside the persistent rail.
        $roots = $xpath->query('//*[@data-service-controls]');
        $this->assertSame(1, $roots->length);
        $this->assertSame(1, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " mh-service-console ")]//*[@data-service-controls]')->length);

        // The old Lifecycle tab is gone: no nav button and no tab pane.
        $this->assertSame(0, $xpath->query('//*[@id="lifecycle-tab"]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " tab-pane ")][@id="lifecycle"]')->length);
    }

    public function test_unavailable_disclosure_is_closed_by_default_and_explains_password_reset(): void
    {
        Http::fake();
        [$account] = $this->accountWithModule('virtualizor', withService: true);

        $html = $this->panelHtml($account);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $details = $xpath->query('//details[@data-sc-unavailable]');
        $this->assertSame(1, $details->length);
        $this->assertFalse($details->item(0)->hasAttribute('open'), 'The unavailable disclosure must be closed by default.');
        $this->assertStringContainsString('This module does not declare guest password reset.', $html);
        $this->assertGreaterThan(0, $xpath->query('//*[@data-sc-unavailable]//button[@disabled][contains(., "Reset password")]')->length);
    }

    public function test_account_with_no_module_renders_the_empty_state_and_no_machine_verbs(): void
    {
        Http::fake();
        [$account] = $this->accountWithModule('unknown-panel', withService: true, linkModule: false);

        $html = $this->panelHtml($account);

        $this->assertStringContainsString('No machine actions.', $html);
        $this->assertStringContainsString('No provisioning module is available for this service', $html);
        $this->assertStringNotContainsString('data-sc-action=', $html);
        $this->assertStringNotContainsString('data-sc-unavailable', $html);
    }

    public function test_account_without_a_service_instance_renders_state_empty_state_and_no_danger_zone(): void
    {
        Http::fake();
        [$account] = $this->accountWithModule('hyperv', withService: false);

        $html = $this->panelHtml($account);

        $this->assertStringContainsString('No linked Service Instance.', $html);
        $this->assertStringContainsString('Status, move and lifecycle controls become available', $html);
        $this->assertStringNotContainsString('Danger zone', $html);
        $this->assertStringNotContainsString('hosting-suspend-service-modal', $html);
    }

    public function test_user_without_hosting_edit_gets_forbidden_on_the_edit_page(): void
    {
        Http::fake();
        [$account] = $this->accountWithModule('hyperv', withService: true);

        $viewer = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'viewer'], ['label' => 'Viewer']);
        $role->permissions()->sync(Permission::firstOrCreate(['name' => 'hosting.view'])->id);
        $viewer->assignRole('viewer');

        $this->actingAs($viewer)
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertForbidden();
    }

    public function test_show_page_has_no_module_actions_card_but_keeps_module_owned_tools(): void
    {
        config(['modules.path' => base_path('modules')]);
        $manager = app(ModuleManager::class);
        $manager->reconcile();

        $modules = [];
        foreach (['ssh-console', 'rdp-console'] as $slug) {
            $module = $manager->find($slug);
            $this->assertNotNull($module, "{$slug} module must be discovered.");
            $manager->activate($module);
            $instance = $manager->resolve($module);
            $this->assertNotNull($instance, "{$slug} provider must resolve.");
            $instance->boot($manager->contextFor($module));
            $modules[$slug] = $module;
        }
        $manager->registerModuleRoutes();
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();

        $product = Product::create(['name' => 'Module tools plan', 'price' => 50]);
        foreach ($modules as $module) {
            ProductModule::create([
                'product_id' => $product->id,
                'module_slug' => $module->slug,
                'enabled' => true,
                'config' => [],
            ]);
        }
        $account = HostingAccount::create([
            'customer_id' => Customer::create(['user_id' => User::factory()->create()->id, 'status' => 'active'])->id,
            'product_id' => $product->id,
            'host_name' => 'modtools-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
        IpAddress::create([
            'subnet_id' => IpSubnet::create(['name' => 'Tools Public Subnet', 'subnet_cidr' => '203.0.113.64/24'])->id,
            'ip_address' => '203.0.113.10',
            'type' => 'public',
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);

        $this->actingAsAdminWith(['hosting.view', 'hosting.manage'])
            ->get(route('admin.hosting.show', $account))
            ->assertOk()
            ->assertDontSee('Module actions', false)
            ->assertSee('Remote Desktop (RDP)')
            ->assertSee('SSH Terminal')
            ->assertSee('Download .rdp')
            ->assertSee('Open Terminal');
    }

    /** @return array{0: HostingAccount, 1: ?ServiceInstance} */
    private function accountWithModule(string $slug, bool $withService, bool $linkModule = true): array
    {
        $server = Server::create([
            'name' => 'srv-'.$slug.'-'.Str::lower(Str::random(6)),
            'ip_address' => '10.0.0.9',
            'server_type' => $slug,
            'api_url' => 'http://10.0.0.9:5985',
            'api_username' => 'admin',
            'api_password_encrypted' => 'SECRET',
            'max_accounts' => 0,
            'status' => 'active',
        ]);
        $product = Product::create(['name' => 'Plan '.$slug, 'price' => 50]);
        if ($linkModule) {
            ProductModule::create([
                'product_id' => $product->id,
                'module_slug' => $slug,
                'enabled' => true,
                'config' => [],
            ]);
        }
        $customer = Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
        $account = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'host_name' => 'host-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        if (! $withService) {
            return [$account->fresh(), null];
        }

        $service = ServiceInstance::create([
            'customer_id' => $customer->id,
            'order_id' => null,
            'server_id' => $server->id,
            'service_tag' => 'HOST-'.$account->id,
            'username' => 'vmuser',
            'provisioning_method' => $slug,
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);

        return [$account->fresh(), $service->fresh()];
    }

    private function panelHtml(HostingAccount $account): string
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $role->permissions()->sync(
            Permission::firstOrCreate(['name' => 'hosting.view'])->id
        );
        $role->permissions()->syncWithoutDetaching(
            Permission::firstOrCreate(['name' => 'hosting.edit'])->id
        );
        $user->assignRole('admin');

        return $this->actingAs($user)
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();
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
