<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\PanelAccount;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Provisioning\PanelAccountActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Operator package/password changes must reach the remote panel through the
 * product's primary module, and a refused remote call must never leave the
 * local records claiming a credential the panel does not have.
 */
final class PanelAccountActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cpanel_password_change_calls_whm_and_updates_the_panel_record(): void
    {
        Http::fake(['*' => Http::response(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => []])]);
        $account = $this->panelAccount('cpanel');

        $result = app(PanelAccountActions::class)->changePassword($account, 'N3w-Passw0rd!');

        $this->assertTrue($result['attempted']);
        $this->assertTrue($result['success']);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/json-api/passwd')
            && str_contains($request->url(), 'user=acct1'));

        $this->assertSame('N3w-Passw0rd!', PanelAccount::sole()->password_encrypted);
    }

    public function test_cpanel_package_change_calls_whm_and_updates_the_plan(): void
    {
        Http::fake(['*' => Http::response(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => []])]);
        $account = $this->panelAccount('cpanel');

        $result = app(PanelAccountActions::class)->changePackage($account, 'gold');

        $this->assertTrue($result['attempted']);
        $this->assertTrue($result['success']);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/json-api/changepackage')
            && str_contains($request->url(), 'package=gold'));

        $this->assertSame('gold', PanelAccount::sole()->plan);
    }

    public function test_whm_refusal_reports_failure_and_leaves_the_panel_record_untouched(): void
    {
        Http::fake(['*' => Http::response(['metadata' => ['result' => 0, 'reason' => 'Package not allowed'], 'data' => []])]);
        $account = $this->panelAccount('cpanel');

        $result = app(PanelAccountActions::class)->changePassword($account, 'N3w-Passw0rd!');

        $this->assertTrue($result['attempted']);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Package not allowed', (string) $result['message']);
        $this->assertNull(PanelAccount::sole()->password_encrypted);
    }

    public function test_module_without_the_capability_is_an_attempted_failure(): void
    {
        Http::fake();
        $account = $this->panelAccount('plesk');

        $result = app(PanelAccountActions::class)->changePassword($account, 'N3w-Passw0rd!');

        $this->assertTrue($result['attempted']);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('does not support', (string) $result['message']);
        Http::assertNothingSent();
    }

    public function test_no_remote_service_means_not_attempted(): void
    {
        Http::fake();
        $account = $this->panelAccount('cpanel', withService: false);

        $result = app(PanelAccountActions::class)->changePackage($account, 'gold');

        $this->assertFalse($result['attempted']);
        $this->assertFalse($result['success']);
        Http::assertNothingSent();
    }

    public function test_admin_password_change_keeps_the_local_value_when_whm_refuses(): void
    {
        Http::fake(['*' => Http::response(['metadata' => ['result' => 0, 'reason' => 'Password too weak'], 'data' => []])]);
        $account = $this->panelAccount('cpanel');
        $account->update(['password' => 'old-secret']);

        $this->actingAs($this->admin())
            ->post(route('admin.hosting.change-password', $account), [
                'password' => 'N3w-Passw0rd!',
                'password_confirmation' => 'N3w-Passw0rd!',
            ])
            ->assertSessionHasErrors('error');

        $this->assertSame('old-secret', $account->fresh()->password);
    }

    public function test_admin_password_change_writes_locally_when_whm_accepts(): void
    {
        Http::fake(['*' => Http::response(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => []])]);
        $account = $this->panelAccount('cpanel');

        $this->actingAs($this->admin())
            ->post(route('admin.hosting.change-password', $account), [
                'password' => 'N3w-Passw0rd!',
                'password_confirmation' => 'N3w-Passw0rd!',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('N3w-Passw0rd!', $account->fresh()->password);
    }

    // ─────────────────────────── helpers ───────────────────────────

    private function panelAccount(string $panel, bool $withService = true): HostingAccount
    {
        $server = Server::create([
            'name' => 'srv-'.$panel,
            'ip_address' => '10.0.0.'.random_int(10, 250),
            'server_type' => $panel,
            'api_url' => 'https://whm.example.test:2087',
            'api_username' => 'root',
            'api_key' => 'whm-token',
            'max_accounts' => 0,
            'status' => 'active',
        ]);
        $product = Product::create([
            'name' => 'Plan '.$panel,
            'price' => 100,
            'provisioning_module' => $panel,
        ]);
        ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => $panel,
            'enabled' => true,
            'config' => ['plan' => 'gold'],
        ]);
        $customer = Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
        $order = Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-'.random_int(10000, 99999),
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'status' => Order::STATUS_ACTIVE,
        ]);
        $account = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'order_id' => $order->id,
            'host_domain' => 'acct.example.test',
            'status' => 'active',
        ]);

        if ($withService) {
            $service = ServiceInstance::create([
                'customer_id' => $customer->id,
                'order_id' => $order->id,
                'server_id' => $server->id,
                'service_tag' => 'SVC-'.$order->order_number,
                'username' => 'acct1',
                'domain' => 'acct.example.test',
                'provisioning_method' => $panel,
                'status' => 'active',
            ]);
            PanelAccount::create([
                'service_instance_id' => $service->id,
                'server_id' => $server->id,
                'panel' => $panel,
                'username' => 'acct1',
                'status' => PanelAccount::STATUS_ACTIVE,
            ]);
        }

        return $account->fresh();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $ids = [];

        foreach (['hosting.view', 'hosting.edit', 'hosting.manage'] as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }

        $role->permissions()->sync($ids);
        $user->assignRole('admin');

        return $user;
    }
}
