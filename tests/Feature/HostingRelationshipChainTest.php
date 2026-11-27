<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceType;
use App\Models\HostingAccount;
use App\Models\InventoryItem;
use App\Models\IpAddress;
use App\Models\IpSubnet;
use App\Models\Server;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostingRelationshipChainTest extends TestCase
{
    use RefreshDatabase;

    private int $serverSequence = 0;

    private int $accountSequence = 0;

    private int $subnetSequence = 0;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeServer(array $overrides = []): Server
    {
        $this->serverSequence++;

        return Server::create(array_merge([
            'name' => "Chain Server {$this->serverSequence}",
            'ip_address' => "10.100.{$this->serverSequence}.1",
            'server_type' => 'cpanel',
        ], $overrides));
    }

    private function makeDevice(string $assetTag): Device
    {
        return Device::create([
            'asset_tag' => $assetTag,
            'device_type_id' => (int) DeviceType::factory()->create(['category' => 'server'])->id,
        ]);
    }

    private function makeAccount(?Server $server = null): HostingAccount
    {
        $this->accountSequence++;

        return HostingAccount::create([
            'customer_id' => $this->accountSequence,
            'product_id' => $this->accountSequence,
            'username' => "chain{$this->accountSequence}",
            'server_id' => $server?->id,
        ]);
    }

    private function makeSubnet(): IpSubnet
    {
        $this->subnetSequence++;

        return IpSubnet::create([
            'name' => "Chain Subnet {$this->subnetSequence}",
            'subnet_cidr' => "10.101.{$this->subnetSequence}.0/24",
            'network_type' => 'private',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeIp(IpSubnet $subnet, string $address, array $overrides = []): IpAddress
    {
        return IpAddress::create(array_merge([
            'subnet_id' => $subnet->id,
            'ip_address' => $address,
        ], $overrides));
    }

    public function test_hosting_account_and_server_resolve_each_other(): void
    {
        $server = $this->makeServer();
        $account = $this->makeAccount($server);

        $this->assertTrue($account->server->is($server));
        $this->assertTrue($server->hostingAccounts->first()->is($account));
    }

    public function test_server_and_device_resolve_each_other(): void
    {
        $device = $this->makeDevice('CHAIN-SERVER-DEVICE');
        $server = $this->makeServer(['device_id' => $device->id]);

        $this->assertTrue($server->device->is($device));
        $this->assertTrue($device->servers->first()->is($server));
    }

    public function test_device_and_inventory_item_resolve_each_other(): void
    {
        $device = $this->makeDevice('CHAIN-DEVICE-ITEM');
        $item = InventoryItem::factory()->create(['device_id' => $device->id]);

        $this->assertTrue($device->inventoryItems->first()->is($item));
        $this->assertTrue($item->device->is($device));
    }

    public function test_chain_traverses_from_hosting_account_down_to_inventory_item(): void
    {
        $device = $this->makeDevice('CHAIN-DOWN-1');
        $server = $this->makeServer(['device_id' => $device->id]);
        $account = $this->makeAccount($server);
        $item = InventoryItem::factory()->create(['device_id' => $device->id]);

        $this->assertTrue($account->server->device->is($device));
        $this->assertTrue($account->server->device->inventoryItems->first()->is($item));
    }

    public function test_chain_traverses_from_inventory_item_up_to_hosting_account(): void
    {
        $device = $this->makeDevice('CHAIN-UP-1');
        $server = $this->makeServer(['device_id' => $device->id]);
        $account = $this->makeAccount($server);
        $item = InventoryItem::factory()->create(['device_id' => $device->id]);

        $this->assertTrue($item->device->servers->first()->is($server));
        $this->assertTrue($item->device->servers->first()->hostingAccounts->first()->is($account));
    }

    public function test_server_owns_ip_address_through_the_morph(): void
    {
        $server = $this->makeServer();
        $ip = $this->makeIp($this->makeSubnet(), '10.101.1.10', [
            'assigned_to_type' => Server::class,
            'assigned_to_id' => $server->id,
            'type' => 'assigned',
        ]);

        $this->assertTrue($server->ipAddresses->first()->is($ip));
        $this->assertTrue($ip->assignedTo->is($server));
        $this->assertSame(Server::class, $ip->assigned_to_type);
        $this->assertNull($ip->device_id);
    }

    public function test_inventory_item_owns_ip_address_through_the_morph(): void
    {
        $item = InventoryItem::factory()->create();
        $ip = $this->makeIp($this->makeSubnet(), '10.101.2.10', [
            'assigned_to_type' => InventoryItem::class,
            'assigned_to_id' => $item->id,
            'type' => 'assigned',
        ]);

        $this->assertTrue($item->ipAddresses->first()->is($ip));
        $this->assertTrue($ip->assignedTo->is($item));
        $this->assertSame(InventoryItem::class, $ip->assigned_to_type);
        $this->assertNull($ip->device_id);
    }

    public function test_device_still_owns_ip_address_through_legacy_device_id(): void
    {
        $device = $this->makeDevice('CHAIN-DEVICE-IP');
        $ip = $this->makeIp($this->makeSubnet(), '10.101.3.10', [
            'device_id' => $device->id,
            'assigned_to_type' => 'device',
            'assigned_to_id' => $device->id,
            'type' => 'assigned',
        ]);

        $this->assertTrue($device->ipAddresses->first()->is($ip));
        $this->assertTrue($ip->device->is($device));
    }

    public function test_no_morph_map_is_registered(): void
    {
        $this->assertSame([], Relation::morphMap());
        $this->assertSame(Server::class, (new Server)->getMorphClass());
        $this->assertSame(InventoryItem::class, (new InventoryItem)->getMorphClass());
    }
}
