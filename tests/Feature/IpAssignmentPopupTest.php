<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceType;
use App\Models\HostingAccount;
use App\Models\IpAddress;
use App\Models\IpSubnet;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Models\Vlan;
use App\Services\IpAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpAssignmentPopupTest extends TestCase
{
    use RefreshDatabase;

    private IpAssignmentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new IpAssignmentService;
    }

    public function test_available_assign_mode_returns_normalized_shape_and_only_free_ips(): void
    {
        $private = $this->makeSubnet('10.40.0.0/24', 'private', 'Private Pool');
        $public = $this->makeSubnet('203.0.113.0/24', 'public', 'Public Pool');
        $free = $this->makeIp($private, '10.40.0.10', ptrRecord: 'free.example.test');
        $this->makeIp($public, '203.0.113.10');
        $occupied = $this->makeIp($private, '10.40.0.11');
        $this->service->assignToOwner($occupied, $this->makeServer());

        $response = $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', [
                'mode' => 'assign',
                'subnet_id' => $private->id,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('results.0.id', $free->id)
            ->assertJsonPath('results.0.ip_address', '10.40.0.10')
            ->assertJsonPath('results.0.ip_version', '4')
            ->assertJsonPath('results.0.type', 'available')
            ->assertJsonPath('results.0.type_label', 'Available')
            ->assertJsonPath('results.0.subnet_cidr', '10.40.0.0/24')
            ->assertJsonPath('results.0.subnet_name', 'Private Pool')
            ->assertJsonPath('results.0.network_type', 'private')
            ->assertJsonPath('results.0.ptr_record', 'free.example.test')
            ->assertJsonPath('results.0.vlan_name', null)
            ->assertJsonPath('results.0.vlan_tag', null);

        $this->assertSame([
            'id', 'ip_address', 'ip_version', 'type', 'type_label',
            'subnet_cidr', 'subnet_name', 'network_type', 'ptr_record',
            'vlan_name', 'vlan_tag',
        ], array_keys($response->json('results.0')));

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', ['q' => '203.0.113']))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.ip_address', '203.0.113.10');

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', ['q' => 'Public Pool']))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.ip_address', '203.0.113.10');
    }

    public function test_available_exposes_vlan_name_and_tag_per_result(): void
    {
        $vlan = Vlan::create(['name' => 'Servers VLAN', 'vlan_id' => 210]);
        $subnet = $this->makeSubnet('10.48.0.0/24');
        $subnet->update(['vlan_id' => $vlan->id]);
        $withVlan = $this->makeIp($subnet, '10.48.0.10');
        $withoutVlan = $this->makeIp($this->makeSubnet('10.48.1.0/24'), '10.48.1.10');

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available'))
            ->assertOk()
            ->assertJsonCount(2, 'results')
            ->assertJsonPath('results.0.id', $withVlan->id)
            ->assertJsonPath('results.0.vlan_name', 'Servers VLAN')
            ->assertJsonPath('results.0.vlan_tag', 210)
            ->assertJsonPath('results.1.id', $withoutVlan->id)
            ->assertJsonPath('results.1.vlan_name', null)
            ->assertJsonPath('results.1.vlan_tag', null);
    }

    public function test_available_vlan_id_returns_only_ips_in_subnets_linked_to_that_vlan(): void
    {
        $vlan = Vlan::create(['name' => 'Tenant VLAN', 'vlan_id' => 900]);
        $otherVlan = Vlan::create(['name' => 'Other VLAN', 'vlan_id' => 901]);
        $linked = $this->makeSubnet('10.49.0.0/24');
        $linked->update(['vlan_id' => $vlan->id]);
        $other = $this->makeSubnet('10.49.1.0/24');
        $other->update(['vlan_id' => $otherVlan->id]);
        $plain = $this->makeSubnet('10.49.2.0/24');
        $wanted = $this->makeIp($linked, '10.49.0.10');
        $this->makeIp($other, '10.49.1.10');
        $this->makeIp($plain, '10.49.2.10');

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', ['vlan_id' => $vlan->id]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $wanted->id)
            ->assertJsonPath('results.0.vlan_tag', 900);
    }

    public function test_available_without_vlan_id_returns_all_matching_ips(): void
    {
        $vlan = Vlan::create(['name' => 'Scoped VLAN', 'vlan_id' => 903]);
        $linked = $this->makeSubnet('10.49.3.0/24');
        $linked->update(['vlan_id' => $vlan->id]);
        $linkedIp = $this->makeIp($linked, '10.49.3.10');
        $plainIp = $this->makeIp($this->makeSubnet('10.49.4.0/24'), '10.49.4.10');

        foreach ([[], ['vlan_id' => '']] as $query) {
            $response = $this->actingAsAdmin()
                ->get(route('admin.ip-addresses.available', $query))
                ->assertOk()
                ->assertJsonCount(2, 'results');

            $this->assertSame(
                [$linkedIp->ip_address, $plainIp->ip_address],
                collect($response->json('results'))->pluck('ip_address')->all(),
            );
        }
    }

    public function test_available_combines_subnet_id_and_vlan_id(): void
    {
        $vlan = Vlan::create(['name' => 'Combined VLAN', 'vlan_id' => 904]);
        $selected = $this->makeSubnet('10.49.5.0/24');
        $selected->update(['vlan_id' => $vlan->id]);
        $excluded = $this->makeSubnet('10.49.6.0/24');
        $excluded->update(['vlan_id' => $vlan->id]);
        $wanted = $this->makeIp($selected, '10.49.5.10');
        $this->makeIp($excluded, '10.49.6.10');

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', [
                'subnet_id' => $selected->id,
                'vlan_id' => $vlan->id,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $wanted->id);
    }

    public function test_available_link_mode_honours_vlan_filter(): void
    {
        $vlan = Vlan::create(['name' => 'Link VLAN', 'vlan_id' => 905]);
        $linked = $this->makeSubnet('10.49.7.0/24');
        $linked->update(['vlan_id' => $vlan->id]);
        $server = $this->makeServer();
        $unassigned = $this->makeIp($linked, '10.49.7.10');
        $mine = $this->makeIp($linked, '10.49.7.11');
        $this->service->assignToOwner($mine, $server);
        $this->makeIp($this->makeSubnet('10.49.8.0/24'), '10.49.8.10');
        $theirs = $this->makeIp($linked, '10.49.7.12');
        $this->service->assignToOwner($theirs, $this->makeServer());

        $response = $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', [
                'mode' => 'link',
                'owner_type' => 'server',
                'owner_id' => $server->id,
                'vlan_id' => $vlan->id,
            ]))
            ->assertOk();

        $this->assertSame(
            [$unassigned->ip_address, $mine->ip_address],
            collect($response->json('results'))->pluck('ip_address')->all(),
        );
    }

    public function test_available_link_mode_allows_unassigned_and_same_owner_ips_only(): void
    {
        $subnet = $this->makeSubnet('10.41.0.0/24', 'private', 'Link Pool');
        $unassigned = $this->makeIp($subnet, '10.41.0.10');
        $mine = $this->makeIp($subnet, '10.41.0.11');
        $theirs = $this->makeIp($subnet, '10.41.0.12');
        $server = $this->makeServer();
        $this->service->assignToOwner($mine, $server);
        $this->service->assignToOwner($theirs, $this->makeServer());

        $response = $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', [
                'mode' => 'link',
                'owner_type' => 'server',
                'owner_id' => $server->id,
            ]))
            ->assertOk();

        $this->assertSame(
            [$unassigned->ip_address, $mine->ip_address],
            collect($response->json('results'))->pluck('ip_address')->all(),
        );

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', [
                'mode' => 'link',
                'owner_type' => 'server',
                'owner_id' => $server->id,
                'q' => 'Link Pool',
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'results');
    }

    public function test_available_clamps_limit_and_reports_has_more(): void
    {
        $subnet = $this->makeSubnet('10.42.0.0/24');
        for ($index = 1; $index <= 11; $index++) {
            $this->makeIp($subnet, '10.42.0.'.$index);
        }

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', ['limit' => 10]))
            ->assertOk()
            ->assertJsonCount(10, 'results')
            ->assertJsonPath('has_more', true);

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', ['limit' => 1000]))
            ->assertOk()
            ->assertJsonCount(11, 'results')
            ->assertJsonPath('has_more', false);

        $this->actingAsAdmin()
            ->get(route('admin.ip-addresses.available', ['limit' => 1]))
            ->assertOk()
            ->assertJsonCount(10, 'results')
            ->assertJsonPath('has_more', true);
    }

    public function test_assign_to_owner_assigns_ips_and_writes_server_primary_ip(): void
    {
        $subnet = $this->makeSubnet('10.43.0.0/24');
        $first = $this->makeIp($subnet, '10.43.0.10');
        $second = $this->makeIp($subnet, '10.43.0.11');
        $server = $this->makeServer();

        $this->actingAsAdmin()
            ->postJson(route('admin.ip-addresses.assign-to-owner'), [
                'owner_type' => 'server',
                'owner_id' => $server->id,
                'ip_address_ids' => [$first->id, $second->id],
                'primary_ip_id' => $second->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(2, 'assigned')
            ->assertJsonCount(0, 'failed')
            ->assertJsonPath('assigned.0', '10.43.0.10')
            ->assertJsonPath('assigned.1', '10.43.0.11');

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $first->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
            'type' => 'assigned',
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $second->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
        ]);
        $this->assertSame('10.43.0.11', $server->fresh()->ip_address);
    }

    public function test_assign_to_owner_reports_partial_failures(): void
    {
        $subnet = $this->makeSubnet('10.44.0.0/24');
        $free = $this->makeIp($subnet, '10.44.0.10');
        $occupied = $this->makeIp($subnet, '10.44.0.11');
        $this->service->assignToOwner($occupied, $this->makeServer());
        $server = $this->makeServer();

        $response = $this->actingAsAdmin()
            ->postJson(route('admin.ip-addresses.assign-to-owner'), [
                'owner_type' => 'server',
                'owner_id' => $server->id,
                'ip_address_ids' => [$free->id, $occupied->id],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('assigned.0', '10.44.0.10')
            ->assertJsonCount(1, 'failed')
            ->assertJsonPath('failed.0.id', $occupied->id);

        $this->assertStringContainsString('already assigned', (string) $response->json('failed.0.message'));
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $free->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
        ]);
    }

    public function test_assign_requires_the_target_owner_permission(): void
    {
        $subnet = $this->makeSubnet('10.45.0.0/24');
        $ip = $this->makeIp($subnet, '10.45.0.10');
        $server = $this->makeServer();

        $this->actingAsIpViewerWithoutOwnerPermission()
            ->postJson(route('admin.ip-addresses.assign-to-owner'), [
                'owner_type' => 'server',
                'owner_id' => $server->id,
                'ip_address_ids' => [$ip->id],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => null,
        ]);
    }

    public function test_pull_next_assigns_requested_count_for_hosting_account(): void
    {
        $subnet = $this->makeSubnet('10.46.0.0/24');
        $first = $this->makeIp($subnet, '10.46.0.10');
        $second = $this->makeIp($subnet, '10.46.0.11');
        $third = $this->makeIp($subnet, '10.46.0.12');
        $account = $this->makeAccount();

        $this->actingAsAdmin()
            ->postJson(route('admin.ip-addresses.pull-next'), [
                'owner_type' => 'hosting_account',
                'owner_id' => $account->id,
                'count' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(2, 'assigned')
            ->assertJsonPath('assigned.0', '10.46.0.10')
            ->assertJsonPath('assigned.1', '10.46.0.11');

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $first->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $second->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', ['id' => $third->id, 'assigned_to_type' => null]);
    }

    public function test_pull_next_for_hosting_account_honours_vlan_id(): void
    {
        $vlan = Vlan::create(['name' => 'Billing VLAN', 'vlan_id' => 906]);
        $linked = $this->makeSubnet('10.52.0.0/24');
        $linked->update(['vlan_id' => $vlan->id]);
        $first = $this->makeIp($linked, '10.52.0.10');
        $second = $this->makeIp($linked, '10.52.0.11');
        $outside = $this->makeIp($this->makeSubnet('10.52.1.0/24'), '10.52.1.10');
        $account = $this->makeAccount();

        $this->actingAsAdmin()
            ->postJson(route('admin.ip-addresses.pull-next'), [
                'owner_type' => 'hosting_account',
                'owner_id' => $account->id,
                'count' => 2,
                'vlan_id' => $vlan->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(2, 'assigned')
            ->assertJsonPath('assigned.0', '10.52.0.10')
            ->assertJsonPath('assigned.1', '10.52.0.11');

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $first->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $second->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', ['id' => $outside->id, 'assigned_to_type' => null]);
    }

    public function test_pull_next_for_other_owner_honours_scope_filters(): void
    {
        $private = $this->makeSubnet('10.47.0.0/24', 'private');
        $public = $this->makeSubnet('198.51.100.0/24', 'public');
        $privateIp = $this->makeIp($private, '10.47.0.10');
        $publicIp = $this->makeIp($public, '198.51.100.10');
        $device = $this->makeDevice();

        $this->actingAsAdmin()
            ->postJson(route('admin.ip-addresses.pull-next'), [
                'owner_type' => 'device',
                'owner_id' => $device->id,
                'count' => 3,
                'network_type' => 'public',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(1, 'assigned')
            ->assertJsonPath('assigned.0', '198.51.100.10');

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $publicIp->id,
            'assigned_to_type' => Device::class,
            'assigned_to_id' => $device->id,
            'device_id' => $device->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', ['id' => $privateIp->id, 'assigned_to_type' => null]);
    }

    public function test_pull_next_returns_error_shape_when_pool_is_exhausted(): void
    {
        $account = $this->makeAccount();

        $this->actingAsAdmin()
            ->postJson(route('admin.ip-addresses.pull-next'), [
                'owner_type' => 'hosting_account',
                'owner_id' => $account->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonCount(0, 'assigned')
            ->assertJsonCount(0, 'failed')
            ->assertJsonPath('message', 'No available IP address found in the requested scope.');
    }

    public function test_pull_requires_the_target_owner_permission(): void
    {
        $account = $this->makeAccount();

        $this->actingAsIpViewerWithoutOwnerPermission()
            ->postJson(route('admin.ip-addresses.pull-next'), [
                'owner_type' => 'hosting_account',
                'owner_id' => $account->id,
            ])
            ->assertForbidden();
    }

    private function actingAsAdmin(): self
    {
        return $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    /**
     * Passes the route-level ip-addresses.view gate but holds none of the
     * owner-specific write permissions the controller must enforce itself.
     */
    private function actingAsIpViewerWithoutOwnerPermission(): self
    {
        $supportRole = Role::where('name', 'support')->firstOrFail();
        $supportRole->permissions()->syncWithoutDetaching(
            Permission::where('name', 'ip-addresses.view')->firstOrFail()->id,
        );

        return $this->actingAs(User::factory()->create(['role' => 'support']));
    }

    private function makeSubnet(string $cidr, string $networkType = 'private', ?string $name = null): IpSubnet
    {
        static $sequence = 0;
        $sequence++;

        return IpSubnet::create([
            'name' => $name ?? "Popup Subnet {$sequence}",
            'subnet_cidr' => $cidr,
            'network_type' => $networkType,
        ]);
    }

    private function makeIp(IpSubnet $subnet, string $address, ?string $ptrRecord = null): IpAddress
    {
        return IpAddress::create([
            'subnet_id' => $subnet->id,
            'ip_address' => $address,
            'ip_version' => '4',
            'type' => 'available',
            'ptr_record' => $ptrRecord,
        ]);
    }

    private function makeServer(): Server
    {
        static $sequence = 0;
        $sequence++;

        return Server::create([
            'name' => "popup-server-{$sequence}",
            'ip_address' => "192.0.2.{$sequence}",
            'server_type' => 'generic',
        ]);
    }

    private function makeDevice(): Device
    {
        static $sequence = 0;
        $sequence++;

        return Device::create([
            'asset_tag' => "POPUP-DEV-{$sequence}",
            'device_type_id' => DeviceType::factory()->create()->id,
        ]);
    }

    private function makeAccount(): HostingAccount
    {
        static $sequence = 0;
        $sequence++;

        return HostingAccount::create([
            'customer_id' => $sequence,
            'product_id' => $sequence,
            'username' => "popup-acct-{$sequence}",
        ]);
    }
}
