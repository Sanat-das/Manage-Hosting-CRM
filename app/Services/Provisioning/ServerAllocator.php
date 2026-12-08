<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Models\HostingAccount;
use App\Models\Product;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerGroupMember;
use App\Models\ServiceInstance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Picks the server a service will be provisioned onto.
 *
 * Server choice is core's job, not the module's: a provisioning module is
 * handed one server and talks to it.
 *
 * Selection:
 *  - Grouped product (`server_group_id` set): only active members of that
 *    group matching the required server_type with spare capacity are
 *    considered, ordered by the group's `load_balancing` strategy:
 *      least_loaded (default) - lowest current load first;
 *      failover              - strict member `priority`, first one with capacity;
 *      round_robin           - rotates across eligible members ordered by id.
 *    No usable member means null: a grouped product never spills onto a
 *    server outside its group.
 *  - Ungrouped product: any active server of the right server_type,
 *    least-loaded.
 *
 * A server at its `max_accounts` ceiling is skipped; `max_accounts = 0` means
 * unlimited. An order that produced both a hosting account and a service
 * instance is counted once, not twice.
 */
class ServerAllocator
{
    public function allocate(?Product $product, ?string $panelType = null): ?Server
    {
        $serverType = $this->resolveServerType($product, $panelType);

        return DB::transaction(function () use ($product, $serverType): ?Server {
            if ($product?->server_group_id !== null) {
                return $this->fromGroup((int) $product->server_group_id, $serverType);
            }

            return $this->leastLoaded(
                Server::query()
                    ->where('status', 'active')
                    ->when($serverType !== null, fn ($q) => $q->where('server_type', $serverType))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
            );
        });
    }

    /**
     * Resolve the canonical server_type to filter by.
     * Explicit $panelType param wins (backward compat for callers passing
     * provisioning_module). Otherwise derive from product->provisioning_module
     * when it is a real automatable type; 'manual'/'custom' map to null => any.
     */
    private function resolveServerType(?Product $product, ?string $panelType): ?string
    {
        $raw = $panelType !== null && trim($panelType) !== '' ? trim($panelType) : null;

        if ($raw === null && $product !== null) {
            $raw = trim((string) ($product->provisioning_module ?? ''));
            if ($raw === '' || in_array($raw, ['manual', 'custom'], true)) {
                return null;
            }
        }

        if ($raw === null || $raw === '' || $raw === 'manual' || $raw === 'custom') {
            return null;
        }

        return $raw;
    }

    /**
     * Strictly inside one group: active members of the right type, with
     * capacity, ordered by the group's load_balancing strategy.
     */
    private function fromGroup(int $groupId, ?string $serverType): ?Server
    {
        $group = ServerGroup::query()->find($groupId);

        if ($group === null) {
            return null;
        }

        $members = ServerGroupMember::query()
            ->where('server_group_id', $groupId)
            ->get(['server_id', 'priority']);

        if ($members->isEmpty()) {
            return null;
        }

        $servers = Server::query()
            ->whereIn('id', $members->pluck('server_id'))
            ->where('status', 'active')
            ->when($serverType !== null, fn ($q) => $q->where('server_type', $serverType))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($servers->isEmpty()) {
            return null;
        }

        return match ($group->load_balancing) {
            'failover' => $this->byPriority($servers, $members),
            'round_robin' => $this->roundRobin($groupId, $this->withCapacity($servers)),
            default => $this->leastLoaded($servers),
        };
    }

    /**
     * Failover: strict member priority, first server with capacity wins.
     * Load only decides whether a server still has room, never the order.
     *
     * @param  Collection<int, Server>  $servers
     * @param  Collection<int, ServerGroupMember>  $members
     */
    private function byPriority(Collection $servers, Collection $members): ?Server
    {
        $priority = $members->pluck('priority', 'server_id');

        $ordered = $servers->sort(fn (Server $a, Server $b) => [$priority[$a->id] ?? 0, $a->id] <=> [$priority[$b->id] ?? 0, $b->id]);

        foreach ($ordered as $server) {
            if ($this->hasCapacity($server)) {
                return $server;
            }
        }

        return null;
    }

    /**
     * Round-robin: a per-group counter in the cache rotates the eligible
     * servers, taken in id order so the sequence is deterministic.
     *
     * @param  Collection<int, Server>  $servers
     */
    private function roundRobin(int $groupId, Collection $servers): ?Server
    {
        $ordered = $servers->sortBy('id')->values();

        if ($ordered->isEmpty()) {
            return null;
        }

        $key = 'server_alloc_rr:'.$groupId;
        $counter = Cache::increment($key);

        if ($counter === false) {
            Cache::put($key, 1);
            $counter = 1;
        }

        return $ordered[((int) $counter - 1) % $ordered->count()];
    }

    /**
     * The server with the lowest load that still has capacity.
     *
     * @param  Collection<int, Server>  $servers
     */
    private function leastLoaded(Collection $servers): ?Server
    {
        $candidate = null;
        $candidateLoad = null;

        foreach ($servers as $server) {
            $load = $this->loadFor($server);

            if (! $this->hasCapacity($server, $load)) {
                continue;
            }

            if ($candidateLoad === null || $load < $candidateLoad) {
                $candidate = $server;
                $candidateLoad = $load;
            }
        }

        return $candidate;
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, Server>
     */
    private function withCapacity(Collection $servers): Collection
    {
        return $servers
            ->filter(fn (Server $server) => $this->hasCapacity($server))
            ->values();
    }

    private function hasCapacity(Server $server, ?int $load = null): bool
    {
        $max = (int) $server->max_accounts;

        return $max === 0 || ($load ?? $this->loadFor($server)) < $max;
    }

    /**
     * Services already on the server, counting each order once.
     *
     * One order can leave both a hosting account and a service instance on
     * the same server; those are two records of one service, so a service
     * instance whose order is represented by a hosting account on this server
     * is skipped. Service instances without an order always count. Two
     * queries, no per-row lookups.
     */
    public function loadFor(Server $server): int
    {
        $hostingOrderIds = HostingAccount::query()
            ->where('server_id', $server->id)
            ->pluck('order_id');

        $represented = $hostingOrderIds
            ->filter(fn ($orderId) => $orderId !== null)
            ->unique()
            ->values()
            ->all();

        $services = ServiceInstance::query()
            ->where('server_id', $server->id)
            ->whereIn('status', ['pending', 'provisioning', 'active', 'suspended'])
            ->when($represented !== [], fn ($query) => $query->where(
                fn ($query) => $query->whereNull('order_id')->orWhereNotIn('order_id', $represented)
            ))
            ->count();

        return $hostingOrderIds->count() + $services;
    }
}
