<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\IpAddress;
use App\Models\IpSubnet;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceInstance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostingIpCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_pull_ip_assigns_next_available_ip(): void
    {
        $subnet = $this->makeSubnet();
        $this->makeIp($subnet, '10.1.0.1', assigned: true); // taken — must be skipped
        $free = $this->makeIp($subnet, '10.1.0.2');
        $account = $this->makeAccount();

        $response = $this->actingAsAdmin()
            ->post(route('admin.hosting.pull-ip', $account));

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $free->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);

        // Pool now exhausted — a second pull must come back with an error.
        $other = $this->makeAccount();
        $this->actingAsAdmin()
            ->post(route('admin.hosting.pull-ip', $other))
            ->assertSessionHas('error');
    }

    public function test_assign_ips_assigns_the_selected_ip(): void
    {
        $subnet = $this->makeSubnet();
        $ip = $this->makeIp($subnet, '10.1.0.5');
        $account = $this->makeAccount();

        $response = $this->actingAsAdmin()
            ->post(route('admin.hosting.assign-ips', $account), ['ip_address_ids' => [$ip->id]]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);
    }

    public function test_assign_ips_surfaces_the_real_reason_for_a_refused_special_type(): void
    {
        $subnet = $this->makeSubnet();
        $free = $this->makeIp($subnet, '10.1.0.6');
        $gateway = $this->makeIp($subnet, '10.1.0.254');
        $gateway->forceFill(['type' => 'gateway'])->save();
        $account = $this->makeAccount();

        $response = $this->actingAsAdmin()
            ->post(route('admin.hosting.assign-ips', $account), ['ip_address_ids' => [$free->id, $gateway->id]]);

        $response->assertRedirect();
        $response->assertSessionHas('success', fn (string $message): bool => str_contains(
            $message,
            'Skipped 1 IP(s): IP address 10.1.0.254 is not available for assignment.',
        ));

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $free->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $gateway->id,
            'type' => 'gateway',
            'assigned_to_type' => null,
        ]);
    }

    public function test_assign_ips_reports_when_none_of_the_selected_ips_can_be_assigned(): void
    {
        $subnet = $this->makeSubnet();
        $account = $this->makeAccount();
        $first = $this->makeIp($subnet, '10.1.0.7', assigned: true);
        $second = $this->makeIp($subnet, '10.1.0.8', assigned: true);

        $response = $this->actingAsAdmin()
            ->post(route('admin.hosting.assign-ips', $account), ['ip_address_ids' => [$first->id, $second->id]]);

        $response->assertRedirect();
        $response->assertSessionHas('error', fn (string $message): bool => str_contains(
            $message,
            'None of the selected IPs could be assigned.',
        ) && str_contains($message, 'is already assigned'));

        // Every row is untouched — still held by its original (server) lease,
        // and the target account holds none of them.
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $first->id,
            'assigned_to_type' => 'server',
            'assigned_to_id' => 999,
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $second->id,
            'assigned_to_type' => 'server',
            'assigned_to_id' => 999,
        ]);
        $this->assertSame(0, IpAddress::where('assigned_to_id', $account->id)->count());
    }

    public function test_release_ip_clears_the_lease(): void
    {
        $subnet = $this->makeSubnet();
        $account = $this->makeAccount();
        $ip = $this->makeIp($subnet, '10.1.0.9');
        $ip->assigned_to_type = HostingAccount::class;
        $ip->assigned_to_id = $account->id;
        $ip->save();

        $response = $this->actingAsAdmin()
            ->post(route('admin.hosting.release-ip', $account), [
                'ip_address_ids' => [$ip->id],
                'reason' => 'Customer request',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => null,
            'assigned_to_id' => null,
        ]);
        $this->assertDatabaseHas('ip_allocation_history', [
            'ip_address_id' => $ip->id,
            'action' => 'released',
            'notes' => 'Customer request',
        ]);
    }

    public function test_ip_actions_require_hosting_manage_permission(): void
    {
        // Panel user WITHOUT the hosting.manage permission.
        $user = User::factory()->create(['role' => 'support']);

        $account = $this->makeAccount();
        $subnet = $this->makeSubnet();
        $ip = $this->makeIp($subnet, '10.1.0.1');

        $this->actingAs($user)->post(route('admin.hosting.pull-ip', $account))->assertForbidden();
        $this->actingAs($user)->post(route('admin.hosting.assign-ips', $account), ['ip_address_ids' => [$ip->id]])->assertForbidden();
        $this->actingAs($user)->post(route('admin.hosting.release-ip', $account), ['ip_address_ids' => [$ip->id]])->assertForbidden();
    }

    public function test_show_page_displays_assigned_ip_read_only(): void
    {
        $subnet = $this->makeSubnet();
        $account = $this->makeAccount();
        $account->update(['status' => 'active']);
        $ip = $this->makeIp($subnet, '10.1.0.21');
        $ip->assigned_to_type = HostingAccount::class;
        $ip->assigned_to_id = $account->id;
        $ip->save();

        $this->actingAsAdmin()
            ->get(route('admin.hosting.show', $account))
            ->assertOk()
            ->assertSee('10.1.0.21')
            // No IP pool browsing...
            ->assertDontSee('Pull Next Available')
            ->assertDontSee('Assign selected')
            // ...and no lifecycle / asset-linking controls (all moved to edit).
            ->assertDontSee('Account suspend')
            ->assertDontSee('Panel password')
            ->assertDontSee('Link a device');
    }

    public function test_edit_page_contains_ip_assignment_controls(): void
    {
        $subnet = $this->makeSubnet();
        $account = $this->makeAccount();
        $this->makeIp($subnet, '10.1.0.22');

        $html = $this->actingAsAdmin()
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee('data-bs-target="#details"', false)
            ->assertDontSee('data-bs-target="#lifecycle"', false)
            ->assertSee('mh-service-console', false)
            ->assertDontSee('data-bs-target="#ips"', false)
            ->assertSee('Assign IPs')
            ->assertSee('data-bs-target="#hosting-ip-assignment"', false)
            ->assertSee('Pull Next Available')
            ->assertSee('Assign selected')
            ->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@id="hosting-ip-assignment"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="ips"]')->length);

        // The free pool is browsed through the full-pool JSON search inside
        // the assignment modal — not a server-rendered slice — so the
        // created IP must be discoverable through that endpoint.
        $this->actingAsAdmin()
            ->get(route('admin.hosting.available-ips', $account).'?q=10.1.0')
            ->assertOk()
            ->assertJsonFragment(['ip_address' => '10.1.0.22']);
    }

    public function test_edit_page_contains_lifecycle_controls(): void
    {
        $subnet = $this->makeSubnet();
        $account = $this->makeAccount();
        $account->update(['status' => 'active']);
        $this->makeIp($subnet, '10.1.0.23');

        // The merged service form needs both a linked ServiceInstance and the
        // hosting.edit gate before it renders alongside the account controls.
        $customer = Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
        $account->update(['customer_id' => $customer->id]);
        ServiceInstance::create([
            'customer_id' => $customer->id,
            'service_tag' => 'HOST-'.$account->id,
            'username' => 'acct-service',
            'provisioning_method' => 'proxmox',
            'status' => 'active',
            'provision_status' => 'provisioned',
        ]);
        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $adminRole->permissions()->syncWithoutDetaching(
            Permission::firstOrCreate(['name' => 'hosting.edit'], ['label' => 'hosting.edit'])->id
        );

        $this->actingAsAdmin()
            ->get(route('admin.hosting.edit', $account))
            ->assertOk()
            ->assertSee('Account suspend')
            ->assertSee('Change package')
            ->assertSee('Panel password')
            // The service status form now lives alongside these account-level controls.
            ->assertSee('name="status"', false);
    }

    private function actingAsAdmin(): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        foreach (['hosting.view', 'hosting.manage'] as $permName) {
            $perm = Permission::firstOrCreate(['name' => $permName], ['label' => ucfirst($permName)]);
            $adminRole->permissions()->syncWithoutDetaching($perm->id);
        }

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function makeSubnet(): IpSubnet
    {
        static $sequence = 0;
        $sequence++;

        return IpSubnet::create([
            'name' => "Test Subnet {$sequence}",
            'subnet_cidr' => "10.{$sequence}.0.0/24",
        ]);
    }

    private function makeIp(IpSubnet $subnet, string $address, bool $assigned = false): IpAddress
    {
        return IpAddress::create([
            'subnet_id' => $subnet->id,
            'ip_address' => $address,
            'assigned_to_type' => $assigned ? 'server' : null,
            'assigned_to_id' => $assigned ? 999 : null,
        ]);
    }

    private function makeAccount(): HostingAccount
    {
        static $sequence = 0;
        $sequence++;

        return HostingAccount::create([
            'customer_id' => $sequence,
            'product_id' => $sequence,
            'username' => "acct{$sequence}",
        ]);
    }
}
