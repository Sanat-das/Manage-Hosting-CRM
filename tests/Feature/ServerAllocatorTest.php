<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Product;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerGroupMember;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Provisioning\ServerAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Covers ServerAllocator's selection rules: a grouped product stays inside
 * its group and follows the group's load_balancing strategy, capacity is
 * honoured, and one order is counted once even when it owns both a hosting
 * account and a service instance.
 */
class ServerAllocatorTest extends TestCase
{
    use RefreshDatabase;

    private ServerAllocator $allocator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->allocator = app(ServerAllocator::class);
    }

    public function test_grouped_product_never_falls_back_to_a_global_server(): void
    {
        $group = $this->makeGroup('least_loaded');
        $groupServer = $this->makeServer('group-full', maxAccounts: 1);
        $this->addMember($group, $groupServer, 1);
        $this->putServiceOn($groupServer, 'SVC-GROUP');

        // Global capacity exists, but a grouped product must not use it.
        $this->makeServer('global-spare');

        $this->assertNull($this->allocator->allocate($this->makeProduct($group), 'cpanel'));
    }

    public function test_grouped_product_with_an_empty_group_returns_null(): void
    {
        $group = $this->makeGroup('least_loaded');
        $this->makeServer('global-spare');

        $this->assertNull($this->allocator->allocate($this->makeProduct($group), 'cpanel'));
    }

    public function test_least_loaded_prefers_the_server_with_fewer_services(): void
    {
        $group = $this->makeGroup('least_loaded');
        $busy = $this->makeServer('busy');
        $quiet = $this->makeServer('quiet');
        $this->addMember($group, $busy, 1);
        $this->addMember($group, $quiet, 1);

        $this->putServiceOn($busy, 'SVC-BUSY-1');
        $this->putServiceOn($busy, 'SVC-BUSY-2');
        $this->putServiceOn($quiet, 'SVC-QUIET-1');

        $this->assertSame($quiet->id, $this->allocator->allocate($this->makeProduct($group), 'cpanel')->id);
    }

    public function test_failover_follows_priority_and_ignores_load_for_ordering(): void
    {
        $group = $this->makeGroup('failover');
        $primary = $this->makeServer('primary');
        $secondary = $this->makeServer('secondary');
        $this->addMember($group, $primary, 1);
        $this->addMember($group, $secondary, 2);

        // The primary is the busier box; failover still prefers it.
        $this->putServiceOn($primary, 'SVC-PRIMARY-1');
        $this->putServiceOn($primary, 'SVC-PRIMARY-2');

        $this->assertSame($primary->id, $this->allocator->allocate($this->makeProduct($group), 'cpanel')->id);

        // Once the primary has no room, failover drops to the next priority.
        $primary->update(['max_accounts' => 2]);

        $this->assertSame($secondary->id, $this->allocator->allocate($this->makeProduct($group), 'cpanel')->id);
    }

    public function test_round_robin_rotates_across_eligible_servers(): void
    {
        $group = $this->makeGroup('round_robin');
        $first = $this->makeServer('rr-1');
        $second = $this->makeServer('rr-2');
        $third = $this->makeServer('rr-3');
        $this->addMember($group, $first, 3);
        $this->addMember($group, $second, 2);
        $this->addMember($group, $third, 1);

        Cache::forget('server_alloc_rr:'.$group->id);

        $product = $this->makeProduct($group);
        $picked = [];

        for ($i = 0; $i < 4; $i++) {
            $picked[] = $this->allocator->allocate($product, 'cpanel')->id;
        }

        // Id order, not member priority: the counter rotates 1,2,3,1.
        $this->assertSame([$first->id, $second->id, $third->id, $first->id], $picked);
    }

    public function test_one_order_with_a_hosting_account_and_a_service_instance_counts_once(): void
    {
        $group = $this->makeGroup('least_loaded');
        $server = $this->makeServer('dedupe', maxAccounts: 2);
        $this->addMember($group, $server, 1);
        $product = $this->makeProduct($group);

        $this->putHostingAccountOn($server, $product, orderId: 500);
        $this->putServiceOn($server, 'SVC-500', orderId: 500);

        // Load is 1, not 2, so the second slot is still free.
        $this->assertSame($server->id, $this->allocator->allocate($product, 'cpanel')->id);

        // A service for another order is a second service and fills the box.
        $this->putServiceOn($server, 'SVC-501', orderId: 501);

        $this->assertNull($this->allocator->allocate($product, 'cpanel'));
    }

    public function test_servers_at_max_accounts_are_skipped(): void
    {
        $group = $this->makeGroup('least_loaded');
        $full = $this->makeServer('full', maxAccounts: 1);
        $spare = $this->makeServer('spare');
        $this->addMember($group, $full, 1);
        $this->addMember($group, $spare, 2);

        $this->putServiceOn($full, 'SVC-FULL');

        $this->assertSame($spare->id, $this->allocator->allocate($this->makeProduct($group), 'cpanel')->id);
    }

    public function test_servers_of_the_wrong_type_are_ignored_inside_a_group(): void
    {
        $group = $this->makeGroup('least_loaded');
        $plesk = $this->makeServer('plesk-box', type: 'plesk');
        $this->addMember($group, $plesk, 1);

        $this->assertNull($this->allocator->allocate($this->makeProduct($group), 'cpanel'));
    }

    public function test_ungrouped_product_uses_the_global_least_loaded_server(): void
    {
        $busy = $this->makeServer('busy');
        $quiet = $this->makeServer('quiet');
        $inactive = $this->makeServer('inactive', status: 'inactive');

        $this->putServiceOn($busy, 'SVC-BUSY');

        $picked = $this->allocator->allocate($this->makeProduct(null), 'cpanel');

        $this->assertSame($quiet->id, $picked->id);
        $this->assertNotSame($inactive->id, $picked->id);
    }

    // ─────────────────────────── helpers ───────────────────────────

    private function makeCustomer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
    }

    private function makeGroup(string $loadBalancing): ServerGroup
    {
        return ServerGroup::create([
            'name' => 'Group '.$loadBalancing,
            'status' => 'active',
            'load_balancing' => $loadBalancing,
        ]);
    }

    private function makeServer(
        string $name,
        string $type = 'cpanel',
        int $maxAccounts = 0,
        string $status = 'active',
    ): Server {
        return Server::create([
            'name' => $name,
            'ip_address' => '10.0.'.random_int(0, 255).'.'.random_int(1, 254),
            'server_type' => $type,
            'max_accounts' => $maxAccounts,
            'status' => $status,
        ]);
    }

    private function addMember(ServerGroup $group, Server $server, int $priority): ServerGroupMember
    {
        return ServerGroupMember::create([
            'server_group_id' => $group->id,
            'server_id' => $server->id,
            'priority' => $priority,
        ]);
    }

    private function makeProduct(?ServerGroup $group = null): Product
    {
        return Product::create([
            'name' => 'Allocator Product',
            'price' => 10,
            'server_group_id' => $group?->id,
        ]);
    }

    private function putServiceOn(
        Server $server,
        string $tag,
        ?int $orderId = null,
        string $status = 'active',
    ): ServiceInstance {
        return ServiceInstance::create([
            'customer_id' => $this->makeCustomer()->id,
            'server_id' => $server->id,
            'service_tag' => $tag,
            'username' => strtolower($tag),
            'order_id' => $orderId,
            'status' => $status,
        ]);
    }

    private function putHostingAccountOn(Server $server, Product $product, ?int $orderId = null): HostingAccount
    {
        return HostingAccount::create([
            'customer_id' => $this->makeCustomer()->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'order_id' => $orderId,
            'username' => 'host'.random_int(1000, 9999),
            'status' => 'active',
        ]);
    }
}
