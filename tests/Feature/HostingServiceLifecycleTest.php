<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProvisioningEvent;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Provisioning\ProvisioningAttempt;
use App\Services\Provisioning\ProvisioningDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The Service Instances admin page is gone; its status, move and lifecycle
 * capabilities now live on the Hosting Account edit page's Lifecycle tab
 * behind hosting.* gates. These tests pin the ported routes and the read-only
 * service resolver.
 */
final class HostingServiceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function adminWith(array $permissionNames, string $roleName = 'admin'): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);
        $ids = [];
        foreach ($permissionNames as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }
        $role->permissions()->sync($ids);
        $user->assignRole($roleName);

        return $user;
    }

    private function server(string $name, string $type = 'proxmox'): Server
    {
        return Server::create([
            'name' => $name,
            'ip_address' => '10.0.0.'.random_int(10, 250),
            'server_type' => $type,
            'max_accounts' => 0,
            'status' => 'active',
        ]);
    }

    private function customer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
    }

    private function product(): Product
    {
        return Product::create(['name' => 'Hosting', 'price' => 50]);
    }

    /**
     * A hosting account with a mirrored ServiceInstance. $byTag leaves the
     * order id null so the HOST-<id> resolver branch is the one exercised.
     *
     * @return array{0: HostingAccount, 1: ServiceInstance, 2: ?Order}
     */
    private function accountWithService(array $serviceOverrides = [], bool $byTag = false): array
    {
        $server = $this->server('pve-'.random_int(100, 999));
        $customer = $this->customer();
        $product = $this->product();

        $order = null;
        if (! $byTag) {
            $order = Order::create([
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'order_number' => 'ORD-'.Str::upper(Str::random(8)),
                'billing_cycle' => 'monthly',
                'quantity' => 1,
                'total' => 100.00,
                'status' => Order::STATUS_PENDING,
            ]);
        }

        $account = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_id' => $order?->id,
            'server_id' => $server->id,
            'host_name' => 'host-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $service = ServiceInstance::create(array_merge([
            'customer_id' => $customer->id,
            'order_id' => $order?->id,
            'server_id' => $server->id,
            'service_tag' => 'HOST-'.$account->id,
            'username' => 'ord'.random_int(1, 999),
            'provisioning_method' => 'proxmox',
            'status' => 'pending',
            'provision_status' => 'pending',
        ], $serviceOverrides));

        return [$account->fresh(), $service->fresh(), $order];
    }

    public function test_edit_keeps_the_accounts_product_selected_when_it_is_outside_hosting_groups(): void
    {
        // The product select lists hosting-group products only; this product
        // has no group. Without an explicit fallback the browser picks the
        // first option and a save silently reassigns the account.
        [$account] = $this->accountWithService();
        $product = $account->product;

        $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('value="'.$product->id.'" data-module="manual" selected', false);
    }

    public function test_restore_reopens_a_terminated_account_and_service(): void
    {
        [$account, $service] = $this->accountWithService([
            'status' => 'terminated',
            'provision_status' => 'terminated',
            'external_id' => 'REMOTE-1',
        ]);
        $account->update(['status' => 'terminated']);

        $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->post(route('admin.hosting.restore', $account))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('pending', $account->fresh()->status);
        $this->assertSame('pending', $service->fresh()->status);
        $this->assertSame('pending', $service->fresh()->provision_status);
        $this->assertNull($service->fresh()->external_id);
    }

    public function test_console_offers_restore_only_for_a_terminated_account(): void
    {
        [$account] = $this->accountWithService();
        $admin = $this->adminWith(['hosting.view', 'hosting.edit']);

        $account->update(['status' => 'terminated']);

        $this->actingAs($admin)
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee('Restore account');

        $account->update(['status' => 'active']);

        $this->actingAs($admin)
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertDontSee('Restore account');
    }

    public function test_edit_form_marks_the_original_product_for_change_confirmation(): void
    {
        [$account] = $this->accountWithService();

        $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee('data-hosting-update-form', false)
            ->assertSee('data-original-product="'.$account->product_id.'"', false);
    }

    public function test_hosting_edit_lifecycle_tab_renders_the_service_lifecycle_card_status_and_move_forms(): void
    {
        [$account] = $this->accountWithService([
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);
        $target = $this->server('new-pve');

        $response = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk();

        // The old "Service lifecycle" card is now the unified Service controls
        // panel: pin its frozen root hook plus the verbatim status/move forms.
        $response->assertSee('data-service-controls', false)
            ->assertSee('mh-service-console', false)
            ->assertSee('Manual status', false)
            ->assertSee('Move to another server', false)
            ->assertSee(route('admin.hosting.service-status', $account), false)
            ->assertSee(route('admin.hosting.move-server', $account), false)
            ->assertSee($target->name, false);
    }

    public function test_hosting_edit_lifecycle_tab_offers_state_appropriate_lifecycle_actions(): void
    {
        [$account, $service] = $this->accountWithService(['status' => 'active']);
        $admin = $this->adminWith(['hosting.view', 'hosting.edit']);
        $lifecycleUrl = route('admin.hosting.edit', $account).'?tab=lifecycle';

        $this->actingAs($admin)
            ->get($lifecycleUrl)
            ->assertOk()
            ->assertSee(route('admin.hosting.service-suspend', $account), false)
            ->assertSee(route('admin.hosting.terminate', $account), false);

        $service->update(['status' => 'suspended', 'provision_status' => 'suspended']);
        $this->actingAs($admin)
            ->get($lifecycleUrl)
            ->assertOk()
            ->assertSee(route('admin.hosting.service-unsuspend', $account), false);

        $service->update(['status' => 'pending', 'provision_status' => 'pending']);
        $this->actingAs($admin)
            ->get($lifecycleUrl)
            ->assertOk()
            ->assertSee(route('admin.hosting.provision', $account), false);
    }

    public function test_service_status_update_persists_status_and_provision_status(): void
    {
        // Tag-only link: exercises the HOST-<id> resolver branch on a write.
        [$account, $service] = $this->accountWithService(['status' => 'pending'], byTag: true);

        $this->actingAs($this->adminWith(['hosting.edit']))
            ->put(route('admin.hosting.service-status', $account), [
                'status' => 'active',
                'provision_status' => 'provisioned',
            ])
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('success');

        $fresh = $service->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertSame('provisioned', $fresh->provision_status);
    }

    public function test_suspend_flips_local_status_only_after_the_module_succeeds(): void
    {
        [$account, $service] = $this->accountWithService([
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);

        $dispatcher = $this->mock(ProvisioningDispatcher::class);
        $dispatcher->shouldReceive('suspend')->once()
            ->andReturn(ProvisioningAttempt::provisioned('suspended', null));

        $this->actingAs($this->adminWith(['hosting.edit']))
            ->post(route('admin.hosting.service-suspend', $account))
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('success');

        $this->assertSame('suspended', $service->fresh()->status);
        $this->assertSame('suspended', $service->fresh()->provision_status);
    }

    public function test_unsuspend_flips_local_status_only_after_the_module_succeeds(): void
    {
        [$account, $service] = $this->accountWithService([
            'status' => 'suspended',
            'provision_status' => 'suspended',
        ]);

        $dispatcher = $this->mock(ProvisioningDispatcher::class);
        $dispatcher->shouldReceive('unsuspend')->once()
            ->andReturn(ProvisioningAttempt::provisioned('unsuspended', null));

        $this->actingAs($this->adminWith(['hosting.edit']))
            ->post(route('admin.hosting.service-unsuspend', $account))
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('success');

        $this->assertSame('active', $service->fresh()->status);
        $this->assertSame('provisioned', $service->fresh()->provision_status);
    }

    public function test_a_refusing_module_leaves_local_status_untouched(): void
    {
        [$account, $service] = $this->accountWithService([
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);

        $dispatcher = $this->mock(ProvisioningDispatcher::class);
        $dispatcher->shouldReceive('suspend')->once()
            ->andReturn(ProvisioningAttempt::failed('panel unreachable', null));
        $dispatcher->shouldReceive('unsuspend')->once()
            ->andReturn(ProvisioningAttempt::failed('panel still unreachable', null));

        $this->actingAs($this->adminWith(['hosting.edit']))
            ->post(route('admin.hosting.service-suspend', $account))
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('error');

        $this->assertSame('active', $service->fresh()->status);
        $this->assertSame('provisioned', $service->fresh()->provision_status);

        $service->update(['status' => 'suspended', 'provision_status' => 'suspended']);

        $this->actingAs($this->adminWith(['hosting.edit']))
            ->post(route('admin.hosting.service-unsuspend', $account))
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('error');

        $this->assertSame('suspended', $service->fresh()->status);
        $this->assertSame('suspended', $service->fresh()->provision_status);
    }

    public function test_all_service_routes_are_gated_by_hosting_edit(): void
    {
        [$account] = $this->accountWithService(['status' => 'pending']);

        $staff = $this->adminWith(['hosting.view']);
        $this->actingAs($staff)->put(route('admin.hosting.service-status', $account))->assertForbidden();
        $this->actingAs($staff)->put(route('admin.hosting.move-server', $account))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.hosting.provision', $account))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.hosting.terminate', $account))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.hosting.service-suspend', $account))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.hosting.service-unsuspend', $account))->assertForbidden();

        $dispatcher = $this->mock(ProvisioningDispatcher::class);
        $dispatcher->shouldReceive('run')->andReturn(ProvisioningAttempt::failed('no module', null));
        $dispatcher->shouldReceive('terminate')->andReturn(ProvisioningAttempt::failed('no module', null));

        $editor = $this->adminWith(['hosting.edit']);
        $this->actingAs($editor)
            ->post(route('admin.hosting.provision', $account))
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('error');
        $this->actingAs($editor)
            ->post(route('admin.hosting.terminate', $account))
            ->assertRedirect(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertSessionHas('error');
    }

    public function test_getting_hosting_pages_do_not_create_a_service_instance(): void
    {
        $account = HostingAccount::create([
            'customer_id' => $this->customer()->id,
            'product_id' => $this->product()->id,
            'host_name' => 'host-'.Str::lower(Str::random(8)),
            'status' => 'pending',
        ]);
        $servicesBefore = ServiceInstance::count();

        $admin = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']));
        $admin->get(route('admin.hosting.show', $account))->assertOk();
        $admin->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->assertSee('No linked Service Instance.', false);

        $this->assertSame($servicesBefore, ServiceInstance::count());
    }

    public function test_provisioning_events_link_a_resolved_service_and_render_orphans_as_plain_text(): void
    {
        [$account, $service] = $this->accountWithService([], byTag: true);

        $orphanTag = 'HOST-'.((int) (HostingAccount::max('id') ?? 0) + 100000);
        $orphan = ServiceInstance::create([
            'customer_id' => $this->customer()->id,
            'service_tag' => $orphanTag,
            'username' => 'ord'.random_int(1, 999),
            'provisioning_method' => 'proxmox',
            'status' => 'pending',
            'provision_status' => 'pending',
        ]);

        foreach ([$service, $orphan] as $linkedService) {
            ProvisioningEvent::create([
                'service_instance_id' => $linkedService->id,
                'event_type' => 'provision',
                'status' => 'completed',
                'event_status' => 'completed',
                'payload' => [],
                'result' => [],
            ]);
        }

        $viewer = $this->adminWith(['provisioning-events.view']);
        $content = $this->actingAs($viewer)
            ->get(route('admin.provisioning-events.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="'.route('admin.hosting.show', $account).'"', $content);
        // Orphan: the service tag is plain text, never a dead link.
        $this->assertStringContainsString('<span>'.$orphanTag.'</span>', $content);

        $this->actingAs($viewer)
            ->get(route('admin.provisioning-events.show', ProvisioningEvent::where('service_instance_id', $orphan->id)->sole()))
            ->assertOk()
            ->assertSee($orphanTag, false)
            ->assertDontSee('admin.service-instances.show', false);

        $servicesBefore = ServiceInstance::count();
        $this->actingAs($viewer)
            ->get(route('admin.provisioning-events.index'))
            ->assertOk();
        $this->assertSame($servicesBefore, ServiceInstance::count());
    }
}
