<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceType;
use App\Models\HostingAccount;
use App\Models\IpAddress;
use App\Models\IpAllocationHistory;
use App\Models\IpSubnet;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Guards the server edit IP picker and device select: the picker links the
 * chosen addresses to the server, the checked primary becomes the server's
 * ip_address, stale server-owned leases are released, and conflicts are
 * rejected by validation before anything is written.
 */
final class ServerEditIpDeviceTest extends TestCase
{
    use RefreshDatabase;

    private int $subnetSequence = 0;

    private int $accountSequence = 0;

    public function test_edit_page_shows_the_ip_picker_and_device_options(): void
    {
        $device = $this->makeDevice('SRV-PICKER-1');
        $server = $this->makeServer('srv-picker', '10.71.0.9', $device);
        $assignedIp = $this->makeIp('10.71.0.10', [
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
            'type' => 'assigned',
        ]);

        $response = $this->actingAsAdminWith(['hosting.manage', 'devices.view'])
            ->get(route('admin.servers.edit', $server));

        $response->assertOk();
        $response->assertSee('name="device_id"', false);
        $response->assertSee('id="device-selection-modal"', false);
        $response->assertSee('name="device-selection-modal-device"', false);
        $response->assertSee('data-device-datacenter-filter', false);
        $response->assertSee('data-device-rack-filter', false);
        $response->assertSee('data-device-type-filter', false);
        $response->assertSee('data-device-status-filter', false);
        $response->assertSee('All datacenters', false);
        $response->assertSee('All racks', false);
        $response->assertSee('All device types', false);
        $response->assertSee('All statuses', false);
        $response->assertSee('server-ip-assignment', false);
        $response->assertSee('Assign IP addresses');
        $response->assertSee($device->asset_tag);
        $response->assertDontSee('name="ip_picker_present"', false);
        $response->assertDontSee('name="ip_address_ids[]"', false);
        $response->assertSee('data-ip-primary-id', false);

        $response->assertSee('<label class="form-label fw-medium">IP addresses</label>', false);
        $response->assertSee('<button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#server-ip-assignment">Assign IP addresses</button>', false);
        $response->assertSee('id="server-ip-assignment"', false);
        $response->assertSee('badge text-bg-light border fw-medium">'.$assignedIp->ip_address.' — '.$assignedIp->subnet->subnet_cidr, false);
    }

    public function test_edit_page_renders_host_as_a_select_of_assigned_ips(): void
    {
        $server = Server::create([
            'name' => 'srv-host-select',
            'ip_address' => '10.71.5.9',
            'server_type' => 'hyperv',
            'api_url' => 'http://10.71.5.9:5985',
            'status' => 'active',
            'max_accounts' => 0,
        ]);
        $assigned = $this->makeIp('10.71.5.10', [
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
            'type' => 'assigned',
        ]);

        $response = $this->actingAsAdminWith(['hosting.manage'])
            ->get(route('admin.servers.edit', $server));

        $response->assertOk();
        $this->assertMatchesRegularExpression('/<select\b[^>]*name="host"/', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/<input\b[^>]*name="host"/', $response->getContent());
        $response->assertSee('— Use server address —');
        $response->assertSee('<option value="'.$assigned->ip_address.'"', false);
    }

    public function test_save_links_both_ips_writes_the_primary_address_and_the_device(): void
    {
        $server = $this->makeServer('srv-save', '10.71.1.9');
        $first = $this->makeIp('10.71.1.10');
        $primary = $this->makeIp('10.71.1.11');
        $device = $this->makeDevice('SRV-SAVE-1');

        $response = $this->actingAsAdminWith(['hosting.manage'])
            ->put(route('admin.servers.update', $server), $this->pickerPayload($server, [$first->id, $primary->id], $primary->id, $device->id));

        $response->assertRedirect(route('admin.servers.show', $server));
        $response->assertSessionHasNoErrors();

        $freshServer = $server->fresh();
        $this->assertSame('10.71.1.11', $freshServer->ip_address);
        $this->assertSame($device->id, $freshServer->device_id);

        foreach ([$first, $primary] as $ip) {
            $this->assertDatabaseHas('ip_addresses', [
                'id' => $ip->id,
                'assigned_to_type' => Server::class,
                'assigned_to_id' => $server->id,
                'type' => 'assigned',
            ]);

            $history = IpAllocationHistory::where('ip_address_id', $ip->id)
                ->where('action', 'assigned')
                ->sole();
            $this->assertSame(Server::class, $history->new_assigned_to_type);
            $this->assertSame($server->id, $history->new_assigned_to_id);
        }
    }

    public function test_resaving_drops_only_the_server_owned_ip_and_preserves_other_owners(): void
    {
        $server = $this->makeServer('srv-resave', '10.71.2.9');
        $device = $this->makeDevice('SRV-RESAVE-1');
        $keep = $this->makeIp('10.71.2.10');
        $drop = $this->makeIp('10.71.2.11');

        $otherServer = $this->makeServer('srv-other', '10.71.2.20');
        $otherServerIp = $this->makeIp('10.71.2.21', [
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $otherServer->id,
            'type' => 'assigned',
        ]);

        $account = $this->makeAccount();
        $accountIp = $this->makeIp('10.71.2.22', [
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
            'type' => 'assigned',
        ]);

        $this->actingAsAdminWith(['hosting.manage'])
            ->put(route('admin.servers.update', $server), $this->pickerPayload($server, [$keep->id, $drop->id], $drop->id, $device->id))
            ->assertSessionHasNoErrors();

        $this->actingAsAdminWith(['hosting.manage'])
            ->put(route('admin.servers.update', $server), $this->pickerPayload($server, [$keep->id], $keep->id, $device->id))
            ->assertSessionHasNoErrors();

        $freshServer = $server->fresh();
        $this->assertSame('10.71.2.10', $freshServer->ip_address);
        $this->assertSame($device->id, $freshServer->device_id);

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $keep->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
            'type' => 'assigned',
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $drop->id,
            'assigned_to_type' => null,
            'assigned_to_id' => null,
            'type' => 'available',
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $otherServerIp->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $otherServer->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $accountIp->id,
            'assigned_to_type' => HostingAccount::class,
            'assigned_to_id' => $account->id,
        ]);

        $this->assertSame(1, IpAllocationHistory::where('ip_address_id', $drop->id)->where('action', 'released')->count());
    }

    public function test_an_ip_owned_by_another_server_is_refused_without_any_mutation(): void
    {
        $device = $this->makeDevice('SRV-CONFLICT-1');
        $server = $this->makeServer('srv-conflict', '10.71.3.9', $device);
        $otherServer = $this->makeServer('srv-conflict-other', '10.71.3.20');
        $taken = $this->makeIp('10.71.3.10', [
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $otherServer->id,
            'type' => 'assigned',
        ]);
        $available = $this->makeIp('10.71.3.11');

        $before = $server->fresh()->getAttributes();
        $historyCount = IpAllocationHistory::count();

        $response = $this->actingAsAdminWith(['hosting.manage'])
            ->put(route('admin.servers.update', $server), $this->pickerPayload($server, [$taken->id, $available->id], $available->id, $device->id));

        $response->assertSessionHasErrors([
            'ip_address_ids.0' => 'This IP is already assigned to Server.',
        ]);

        $this->assertSame($before, $server->fresh()->getAttributes());
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $taken->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $otherServer->id,
        ]);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $available->id,
            'assigned_to_type' => null,
            'assigned_to_id' => null,
            'type' => 'available',
        ]);
        $this->assertSame($historyCount, IpAllocationHistory::count());
    }

    public function test_a_soft_deleted_device_is_refused_by_validation(): void
    {
        $server = $this->makeServer('srv-bad-device', '10.71.4.9');
        $ip = $this->makeIp('10.71.4.10');
        $device = $this->makeDevice('SRV-DELETED');
        $device->delete();

        $response = $this->actingAsAdminWith(['hosting.manage'])
            ->put(route('admin.servers.update', $server), $this->pickerPayload($server, [$ip->id], $ip->id, $device->id));

        $response->assertSessionHasErrors('device_id');

        $this->assertNull($server->fresh()->device_id);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => null,
            'assigned_to_id' => null,
            'type' => 'available',
        ]);
    }

    /**
     * @param  list<int>  $ipAddressIds
     * @return array<string, mixed>
     */
    private function pickerPayload(Server $server, array $ipAddressIds, int $primaryIpId, ?int $deviceId = null): array
    {
        return [
            'name' => $server->name,
            'server_type' => 'generic',
            'status' => 'active',
            'max_accounts' => 0,
            'ip_picker_present' => '1',
            'ip_address_ids' => $ipAddressIds,
            'primary_ip_id' => $primaryIpId,
            'device_id' => $deviceId,
        ];
    }

    private function makeServer(string $name, string $ipAddress, ?Device $device = null): Server
    {
        return Server::create([
            'name' => $name,
            'ip_address' => $ipAddress,
            'device_id' => $device?->id,
            'server_type' => 'generic',
            'status' => 'active',
            'max_accounts' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeIp(string $address, array $overrides = []): IpAddress
    {
        $this->subnetSequence++;

        return IpAddress::create(array_merge([
            'subnet_id' => IpSubnet::create([
                'name' => "Server Edit Subnet {$this->subnetSequence}",
                'subnet_cidr' => "10.71.{$this->subnetSequence}.0/24",
                'network_type' => 'private',
            ])->id,
            'ip_address' => $address,
            'type' => 'available',
        ], $overrides));
    }

    private function makeDevice(string $assetTag): Device
    {
        return Device::create([
            'asset_tag' => $assetTag,
            'device_type_id' => (int) DeviceType::factory()->create()->id,
        ]);
    }

    private function makeAccount(): HostingAccount
    {
        $this->accountSequence++;

        return HostingAccount::create([
            'customer_id' => $this->accountSequence,
            'product_id' => $this->accountSequence,
            'username' => "srv-edit-account-{$this->accountSequence}",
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
