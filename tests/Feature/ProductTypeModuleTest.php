<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EmailTemplate;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerGroupMember;
use App\Models\User;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Provisioning\ProvisioningDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Product type is a property of a product AND a contract of its provisioning
 * module: the registry declares which types each builtin can serve, the
 * product form enforces that contract, and the admin pages display the stored
 * value. The dispatcher additionally treats the primary module slug as the
 * only provisioning route, ignoring any trailing mode and any module links.
 */
final class ProductTypeModuleTest extends TestCase
{
    use RefreshDatabase;

    private IntegrationRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = app(IntegrationRegistry::class);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function moduleProductTypes(): array
    {
        return [
            'panel module' => ['cpanel', ['shared_hosting', 'reseller_hosting']],
            'hyperv' => ['hyperv', ['vps', 'dedicated']],
            'proxmox' => ['proxmox', ['vps', 'dedicated']],
            'virtualizor' => ['virtualizor', ['vps']],
            'unknown' => ['not-a-module', []],
        ];
    }

    #[DataProvider('moduleProductTypes')]
    public function test_registry_declares_the_product_types_a_module_supports(string $module, array $expected): void
    {
        $this->assertSame($expected, $this->registry->productTypesFor($module));
    }

    // ───────────────────────── validation ─────────────────────────

    public function test_cpanel_accepts_a_declared_product_type(): void
    {
        $this->actingAsAdmin();

        $this->post(route('admin.products.store'), $this->payload([
            'name' => 'Reseller cPanel',
            'provisioning_module' => 'cpanel',
            'product_type' => 'reseller_hosting',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            'reseller_hosting',
            Product::where('name', 'Reseller cPanel')->firstOrFail()->product_type
        );
    }

    public function test_cpanel_rejects_a_product_type_it_does_not_declare(): void
    {
        $this->actingAsAdmin();

        $this->from(route('admin.products.create'))
            ->post(route('admin.products.store'), $this->payload([
                'provisioning_module' => 'cpanel',
                'product_type' => 'vps',
            ]))
            ->assertRedirect(route('admin.products.create'))
            ->assertSessionHasErrors([
                'product_type' => 'cPanel/WHM Provisioning supports only: shared_hosting, reseller_hosting.',
            ]);

        $this->assertDatabaseMissing('products', ['name' => 'Typed Hosting Plan']);
    }

    public function test_manual_accepts_any_canonical_product_type(): void
    {
        $this->actingAsAdmin();

        $this->post(route('admin.products.store'), $this->payload([
            'name' => 'SSL Certificate',
            'product_type' => 'ssl_certificate',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            'ssl_certificate',
            Product::where('name', 'SSL Certificate')->firstOrFail()->product_type
        );
    }

    public function test_product_type_is_required(): void
    {
        $this->actingAsAdmin();

        $payload = $this->payload();
        unset($payload['product_type']);

        $this->post(route('admin.products.store'), $payload)
            ->assertSessionHasErrors('product_type');

        $this->assertDatabaseMissing('products', ['name' => 'Typed Hosting Plan']);
    }

    // ───────────────────────── rendering + persistence ─────────────────────────

    public function test_create_and_edit_forms_render_the_product_type_select(): void
    {
        $this->actingAsAdmin();
        $product = $this->makeProduct(['product_type' => 'reseller_hosting']);
        ServerGroup::create(['name' => 'Rendered Group', 'status' => 'active', 'load_balancing' => 'round_robin', 'allowed_server_type' => 'cpanel']);

        $this->get(route('admin.products.create'))
            ->assertOk()
            ->assertSee('name="product_type"', false)
            ->assertSee('value="reseller_hosting"', false)
            ->assertSee('value="ssl_certificate"', false);

        $this->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('name="product_type"', false)
            ->assertSee('value="reseller_hosting" selected', false)
            ->assertSee('data-allowed-type="cpanel"', false);
    }

    public function test_server_group_without_a_server_of_the_module_type_is_rejected(): void
    {
        $this->actingAsAdmin();
        $group = ServerGroup::create(['name' => 'Empty cPanel Group', 'status' => 'active', 'load_balancing' => 'round_robin', 'allowed_server_type' => 'cpanel']);

        $this->post(route('admin.products.store'), $this->payload([
            'provisioning_module' => 'cpanel|auto',
            'product_type' => 'shared_hosting',
            'server_group_id' => $group->id,
        ]))->assertSessionHasErrors('server_group_id');

        $server = Server::create([
            'name' => 'cp-1',
            'ip_address' => '10.0.0.21',
            'server_type' => 'cpanel',
            'max_accounts' => 0,
            'status' => 'active',
        ]);
        ServerGroupMember::create(['server_group_id' => $group->id, 'server_id' => $server->id, 'priority' => 1]);

        $this->post(route('admin.products.store'), $this->payload([
            'name' => 'With cPanel Server',
            'provisioning_module' => 'cpanel|auto',
            'product_type' => 'shared_hosting',
            'server_group_id' => $group->id,
        ]))->assertSessionHasNoErrors();
    }

    public function test_update_persists_the_chosen_product_type(): void
    {
        $this->actingAsAdmin();
        $product = $this->makeProduct();

        $this->put(route('admin.products.update', $product), $this->payload([
            'name' => $product->name,
            'product_type' => 'domain',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('domain', $product->fresh()->product_type);
    }

    public function test_show_and_index_display_the_product_type(): void
    {
        $this->actingAsAdmin();
        $product = $this->makeProduct([
            'name' => 'Reseller Hosting Plan',
            'product_type' => 'reseller_hosting',
        ]);

        $this->get(route('admin.products.show', $product))
            ->assertOk()
            ->assertSee('Reseller Hosting');

        $this->get(route('admin.products.index'))
            ->assertOk()
            ->assertSee('Reseller Hosting');
    }

    // ───────────────────────── dispatcher ─────────────────────────

    public function test_module_for_uses_the_primary_slug_without_the_trailing_mode(): void
    {
        $product = $this->makeProduct(['provisioning_module' => 'cpanel|manual']);

        $this->assertSame('cpanel', app(ProvisioningDispatcher::class)->moduleFor($product));
    }

    // ───────────────────────── helpers ─────────────────────────

    private function actingAsAdmin(): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $ids = [];

        foreach (['products.view', 'products.create', 'products.edit'] as $name) {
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
            'name' => 'Typed Hosting Plan',
            'billing_cycle' => 'monthly',
            'payment_type' => 'recurring',
            'provisioning_module' => 'manual',
            'product_type' => 'shared_hosting',
            'status' => 'active',
            'gst_type' => 'standard',
            'quantity_behaviour' => 'multiple_services',
            'pricing' => ['monthly' => ['price' => '499.00', 'setup_fee' => '0']],
        ], $overrides);
    }

    public function test_edit_keeps_inactive_stored_references_selectable(): void
    {
        $this->actingAsAdmin();

        $group = ServerGroup::create(['name' => 'Retired Group', 'status' => 'inactive', 'load_balancing' => 'round_robin']);
        $template = EmailTemplate::create(['name' => 'Retired Template', 'subject' => 'Hi', 'body' => 'Hi', 'status' => 'inactive']);
        $product = $this->makeProduct([
            'server_group_id' => $group->id,
            'welcome_email_template_id' => $template->id,
            'provisioning_module' => 'ok-module',
        ]);

        // Without the fallback the browser would select the first option and
        // a save would rewrite all three references.
        $this->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('Retired Group')
            ->assertSee('Retired Template')
            ->assertSee('value="ok-module|auto"', false)
            ->assertSee('(inactive)');
    }

    /** @param array<string, mixed> $overrides */
    private function makeProduct(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Product Type Fixture',
            'price' => 100.00,
            'billing_cycle' => 'monthly',
            'provisioning_module' => 'manual',
            'product_type' => 'shared_hosting',
            'show_in_order' => true,
            'status' => 'active',
        ], $overrides));
    }
}
