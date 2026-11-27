<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceType;
use App\Models\InventoryItem;
use App\Models\IpAddress;
use App\Models\IpAllocationHistory;
use App\Models\IpSubnet;
use App\Models\Server;
use App\Services\IpAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpAssignmentOwnerTest extends TestCase
{
    use RefreshDatabase;

    private IpAssignmentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new IpAssignmentService;
    }

    public function test_assigning_a_server_writes_fqcn_morph_pair_and_leaves_device_id_null(): void
    {
        $ip = $this->makeIp('10.20.0.1');
        $server = $this->makeServer();

        $this->service->assignToOwner($ip, $server);

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
            'device_id' => null,
            'type' => 'assigned',
        ]);
        $this->assertSame('assigned', $ip->fresh()->status);
    }

    public function test_assigning_an_inventory_item_writes_fqcn_morph_pair_and_leaves_device_id_null(): void
    {
        $ip = $this->makeIp('10.20.0.2');
        $item = InventoryItem::factory()->create();

        $this->service->assignToOwner($ip, $item);

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => InventoryItem::class,
            'assigned_to_id' => $item->id,
            'device_id' => null,
            'type' => 'assigned',
        ]);
    }

    public function test_assigning_a_device_still_dual_writes_morph_and_device_id(): void
    {
        $ip = $this->makeIp('10.20.0.3');
        $device = $this->makeDevice();

        $this->service->assignToAsset($ip, $device);

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => Device::class,
            'assigned_to_id' => $device->id,
            'device_id' => $device->id,
        ]);
    }

    public function test_second_assignment_to_an_occupied_ip_is_refused(): void
    {
        $ip = $this->makeIp('10.20.0.4');
        $server = $this->makeServer();
        $otherServer = $this->makeServer();
        $this->service->assignToOwner($ip, $server);

        try {
            $this->service->assignToOwner($ip, $otherServer);
            $this->fail('A second owner must not silently steal a leased IP.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('This IP is already assigned to Server.', $exception->getMessage());
        }

        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
        ]);
        $this->assertSame(1, IpAllocationHistory::where('ip_address_id', $ip->id)->where('action', 'assigned')->count());
    }

    public function test_allocation_history_records_fqcn_owner_types(): void
    {
        $ip = $this->makeIp('10.20.0.5');
        $item = InventoryItem::factory()->create();
        $this->service->assignToOwner($ip, $item);

        $assigned = IpAllocationHistory::where('ip_address_id', $ip->id)->where('action', 'assigned')->sole();
        $this->assertNull($assigned->previous_assigned_to_type);
        $this->assertSame(InventoryItem::class, $assigned->new_assigned_to_type);
        $this->assertSame($item->id, $assigned->new_assigned_to_id);

        $this->service->releaseFromOwner($ip);

        $released = IpAllocationHistory::where('ip_address_id', $ip->id)->where('action', 'released')->sole();
        $this->assertSame(InventoryItem::class, $released->previous_assigned_to_type);
        $this->assertSame($item->id, $released->previous_assigned_to_id);
        $this->assertNull($released->new_assigned_to_type);
        $this->assertDatabaseHas('ip_addresses', [
            'id' => $ip->id,
            'assigned_to_type' => null,
            'assigned_to_id' => null,
            'device_id' => null,
            'type' => 'available',
        ]);
    }

    private function makeIp(string $address): IpAddress
    {
        static $sequence = 0;
        $sequence++;

        return IpAddress::create([
            'subnet_id' => IpSubnet::create([
                'name' => "Owner Test Subnet {$sequence}",
                'subnet_cidr' => "10.{$sequence}.0.0/24",
                'network_type' => 'private',
            ])->id,
            'ip_address' => $address,
        ]);
    }

    private function makeServer(): Server
    {
        static $sequence = 0;
        $sequence++;

        return Server::create([
            'name' => "owner-test-server-{$sequence}",
            'ip_address' => "192.0.2.{$sequence}",
            'server_type' => 'generic',
        ]);
    }

    private function makeDevice(): Device
    {
        static $sequence = 0;
        $sequence++;

        return Device::create([
            'asset_tag' => "OWNER-DEV-{$sequence}",
            'device_type_id' => DeviceType::factory()->create()->id,
        ]);
    }
}
