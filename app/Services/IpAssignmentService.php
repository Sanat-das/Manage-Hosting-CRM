<?php

namespace App\Services;

use App\Exceptions\NoAvailableIpException;
use App\Models\Device;
use App\Models\HostingAccount;
use App\Models\IpAddress;
use App\Models\IpAllocationHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Leases IP addresses from the existing IPAM pool to hosting accounts.
 *
 * An address is available while its `assigned_to_type` is NULL. Every
 * lease/release runs in a transaction and re-selects the target row under
 * a FOR UPDATE lock, so two concurrent leases cannot hand out the same
 * address. Every mutation is recorded in `ip_allocation_history` with a
 * JSON snapshot of the row as it was before the change.
 */
class IpAssignmentService
{
    /**
     * Lease the lowest-id available IP, optionally scoped to a subnet,
     * a datacenter (resolved through the owning subnet), and/or a subnet
     * network type (public / private / management / storage / dmz).
     *
     * Public vs. private is a property of the owning SUBNET (network_type),
     * not of the address row, so the network-type filter rides through the
     * subnet relation.
     *
     * @throws NoAvailableIpException when no free address exists in scope
     */
    public function assignNextAvailable(HostingAccount $account, ?int $subnetId = null, ?int $datacenterId = null, ?string $networkType = null): ?IpAddress
    {
        return DB::transaction(function () use ($account, $subnetId, $datacenterId, $networkType) {
            $ip = IpAddress::query()
                ->whereNull('assigned_to_type')
                ->where('type', 'available')
                ->when($subnetId !== null, fn ($query) => $query->where('subnet_id', $subnetId))
                ->when($datacenterId !== null, fn ($query) => $query->whereHas('subnet', fn ($subnet) => $subnet->where('datacenter_id', $datacenterId)))
                ->when($networkType !== null, fn ($query) => $query->whereHas('subnet', fn ($subnet) => $subnet->where('network_type', $networkType)))
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($ip === null) {
                throw new NoAvailableIpException('No available IP address found in the requested scope.');
            }

            return $this->lease($account, $ip, "Assigned next available IP {$ip->ip_address} to hosting account {$account->id}");
        });
    }

    /**
     * Lease the next N available IPs (up to $count) from the pool, each with
     * its own history row. Stops early when the pool runs out; throws when no
     * address could be assigned at all.
     *
     * @return Collection<int, IpAddress>
     *
     * @throws NoAvailableIpException when no free address exists in scope
     */
    public function assignNextAvailableMany(HostingAccount $account, int $count = 1, ?int $subnetId = null, ?int $datacenterId = null, ?string $networkType = null): Collection
    {
        $assigned = collect();

        for ($i = 0; $i < max(1, $count); $i++) {
            try {
                $assigned->push($this->assignNextAvailable($account, $subnetId, $datacenterId, $networkType));
            } catch (NoAvailableIpException) {
                break; // pool exhausted in scope
            }
        }

        if ($assigned->isEmpty()) {
            throw new NoAvailableIpException('No available IP address found in the requested scope.');
        }

        return $assigned;
    }

    /**
     * Lease a specific, currently unassigned IP to the account.
     *
     * @throws NoAvailableIpException when the address does not exist or is already assigned
     */
    public function assignSpecific(HostingAccount $account, int $ipAddressId): IpAddress
    {
        return DB::transaction(function () use ($account, $ipAddressId) {
            $ip = IpAddress::query()
                ->whereKey($ipAddressId)
                ->lockForUpdate()
                ->first();

            if ($ip === null) {
                throw new NoAvailableIpException("IP address {$ipAddressId} does not exist.");
            }

            if ($ip->assigned_to_type !== null) {
                throw new NoAvailableIpException("IP address {$ip->ip_address} is already assigned.");
            }

            // Mirror the safe assignNextAvailable() availability condition:
            // a special-type row (gateway / broadcast / network / reserved /
            // floating / nat) is not part of the leasable pool, and leasing it
            // would overwrite its type. Only an unassigned `available` row may
            // be leased.
            if ($ip->type !== 'available') {
                throw new NoAvailableIpException("IP address {$ip->ip_address} is not available for assignment.");
            }

            return $this->lease($account, $ip, "Assigned IP {$ip->ip_address} to hosting account {$account->id}");
        });
    }

    /**
     * Lease several specific IPs in one call. Each address is attempted
     * independently (one transaction each, under a row lock), so an
     * already-assigned address does not roll back the others.
     *
     * @param  list<int>  $ipAddressIds
     * @return array{assigned: Collection<int, IpAddress>, failed: array<int, string>} failed keyed by ip id
     */
    public function assignMany(HostingAccount $account, array $ipAddressIds): array
    {
        $assigned = collect();
        $failed = [];

        foreach ($ipAddressIds as $id) {
            try {
                $assigned->push($this->assignSpecific($account, $id));
            } catch (NoAvailableIpException $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        return ['assigned' => $assigned, 'failed' => $failed];
    }

    /**
     * Release every IP currently leased to the account back to the pool.
     * No-op when the account holds no leases. An account can hold a public
     * and a private lease at once (products with both flags), so all of
     * them are released, each with its own history row. Pass $ipAddressId
     * to release a single lease instead.
     */
    public function release(HostingAccount $account, ?string $reason = null, ?int $ipAddressId = null): void
    {
        DB::transaction(function () use ($account, $reason, $ipAddressId) {
            $ips = IpAddress::query()
                ->where('assigned_to_type', HostingAccount::class)
                ->where('assigned_to_id', $account->id)
                ->when($ipAddressId !== null, fn ($query) => $query->where('id', $ipAddressId))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($ips as $ip) {
                $snapshot = json_encode($ip->getAttributes());

                $ip->assigned_to_type = null;
                $ip->assigned_to_id = null;
                $ip->type = 'available';
                $ip->save();

                $this->writeHistory(
                    $ip,
                    'released',
                    HostingAccount::class,
                    $account->id,
                    null,
                    null,
                    $snapshot,
                    $reason ?? "Released IP {$ip->ip_address} from hosting account {$account->id}",
                );
            }
        });
    }

    /**
     * Link an IP address to any model owner through the polymorphic
     * assignment columns, so IPAM reads the address as assigned and the
     * hosting leasing pool (scopeAvailable) skips it.
     *
     * The row is re-selected under a FOR UPDATE lock inside a transaction.
     * A conflicting owner throws; re-linking the same owner is a no-op so a
     * re-saved picker chip does not write a duplicate history row. The
     * `type` column is promoted to assigned only from available, preserving
     * reserved / gateway / etc. Device owners also carry the legacy
     * `device_id` dual-write; every other owner leaves it null.
     */
    public function assignToOwner(IpAddress $ip, Model $owner): void
    {
        DB::transaction(function () use ($ip, $owner): void {
            $fresh = IpAddress::query()->whereKey($ip->getKey())->lockForUpdate()->firstOrFail();

            $conflict = $this->linkConflictMessage($fresh, $owner);

            if ($conflict !== null) {
                throw new \RuntimeException($conflict);
            }

            $morphClass = $owner->getMorphClass();
            $ownerId = (int) $owner->getKey();

            if ($this->isSameOwner($fresh, $morphClass, $ownerId)) {
                return;
            }

            $snapshot = json_encode($fresh->getAttributes());
            $previousType = $fresh->assigned_to_type;
            $previousId = $fresh->assigned_to_id;

            $fresh->assigned_to_type = $morphClass;
            $fresh->assigned_to_id = $ownerId;

            if ($owner instanceof Device) {
                $fresh->device_id = $ownerId;
            }

            if ($fresh->type === 'available') {
                $fresh->type = 'assigned';
            }

            $fresh->save();

            $this->writeHistory(
                $fresh,
                'assigned',
                $previousType,
                $previousId,
                $morphClass,
                $ownerId,
                $snapshot,
                $owner instanceof Device
                    ? "Assigned IP {$fresh->ip_address} to asset {$owner->asset_tag}"
                    : "Assigned IP {$fresh->ip_address} to {$this->assignmentLabel($morphClass)} #{$ownerId}",
            );
        });
    }

    /**
     * Backward-compatible device entry point. Existing views, controllers and
     * tests call this name; it delegates to the generic owner method.
     */
    public function assignToAsset(IpAddress $ip, Device $asset): void
    {
        $this->assignToOwner($ip, $asset);
    }

    /**
     * Release the owner currently recorded on the IP, clearing the morph
     * pair and returning an `assigned` address to the pool. The legacy
     * `device_id` pointer is cleared for device leases; when a non-device
     * owner carries a stale `device_id` from the old dual-write, only that
     * stale pointer is cleared and the real owner lease is preserved.
     * A no-op when nothing is linked, so it is safe to call for every row
     * that is no longer chosen.
     */
    public function releaseFromOwner(IpAddress $ip, ?string $reason = null): void
    {
        DB::transaction(function () use ($ip, $reason): void {
            $fresh = IpAddress::query()->whereKey($ip->getKey())->lockForUpdate()->firstOrFail();

            $type = $fresh->assigned_to_type;
            $deviceLink = $fresh->device_id !== null;

            if ($type === null && ! $deviceLink) {
                return;
            }

            $snapshot = json_encode($fresh->getAttributes());
            $previousType = $type;
            $previousId = $fresh->assigned_to_id;

            $tag = $deviceLink
                ? Device::query()->whereKey($fresh->device_id)->value('asset_tag')
                : null;
            $assetLabel = $tag ?? $fresh->device_id ?? $previousId ?? $fresh->id;

            $keepsNonDeviceOwner = $deviceLink && $type !== null && $type !== '' && ! $this->isDeviceMorph($type);

            $fresh->device_id = null;

            if (! $keepsNonDeviceOwner) {
                $fresh->assigned_to_type = null;
                $fresh->assigned_to_id = null;
            }

            if ($fresh->assigned_to_type === null && $fresh->type === 'assigned') {
                $fresh->type = 'available';
            }

            $fresh->save();

            $this->writeHistory(
                $fresh,
                'released',
                $previousType,
                $previousId,
                null,
                null,
                $snapshot,
                $reason ?? "Unlinked IP {$fresh->ip_address} from asset {$assetLabel}",
            );
        });
    }

    /**
     * Backward-compatible device entry point. Delegates to the generic
     * release method, which preserves the legacy dual-written-row behaviour.
     */
    public function releaseFromAsset(IpAddress $ip, ?string $reason = null): void
    {
        $this->releaseFromOwner($ip, $reason);
    }

    /**
     * Human-readable reason the given IP cannot be linked to the owner, or
     * null when it can. Shared by the device, IP and owner picker validation
     * closures so every form rejects the same conflicts with the same wording.
     * A numeric string is treated as a legacy device id so existing callers
     * that pass an id keep working.
     */
    public function linkConflictMessage(IpAddress $ip, Model|string $owner): ?string
    {
        [$ownerMorph, $ownerId] = $this->ownerIdentity($owner);

        $type = $ip->assigned_to_type;

        if ($type !== null
            && $type !== ''
            && $this->morphMatches($type, $ownerMorph)
            && ($ownerId === null || (int) $ip->assigned_to_id === $ownerId)
            && ($ip->device_id === null || $ownerId === null || (int) $ip->device_id === $ownerId)) {
            return null;
        }

        if ($ip->device_id !== null) {
            return $ownerMorph === Device::class && $ownerId !== null && (int) $ip->device_id === $ownerId
                ? null
                : 'This IP is already linked to another asset.';
        }

        if ($type !== null && $type !== '') {
            if ($this->isDeviceMorph($type)) {
                return 'This IP is already linked to another asset.';
            }

            return 'This IP is already assigned to '.$this->assignmentLabel($type).'.';
        }

        return null;
    }

    /**
     * Resolve the morph class and optional id of a prospective owner.
     *
     * @return array{0: string, 1: ?int}
     */
    private function ownerIdentity(Model|string $owner): array
    {
        if ($owner instanceof Model) {
            return [$owner->getMorphClass(), (int) $owner->getKey()];
        }

        if (is_numeric($owner)) {
            return [Device::class, (int) $owner];
        }

        return [$owner, null];
    }

    private function isDeviceMorph(string $type): bool
    {
        return $type === Device::class || $type === 'device';
    }

    private function morphMatches(string $type, string $morphClass): bool
    {
        return $type === $morphClass || ($morphClass === Device::class && $this->isDeviceMorph($type));
    }

    private function isSameOwner(IpAddress $ip, string $morphClass, int $ownerId): bool
    {
        if ($ip->assigned_to_type === null
            || ! $this->morphMatches($ip->assigned_to_type, $morphClass)
            || (int) $ip->assigned_to_id !== $ownerId) {
            return false;
        }

        return $morphClass !== Device::class || (int) $ip->device_id === $ownerId;
    }

    /**
     * The readable owner kind for a stored morph value (short code or the
     * HostingAccount class-string).
     */
    private function assignmentLabel(string $type): string
    {
        return match ($type) {
            HostingAccount::class => 'hosting account',
            'customer' => 'customer',
            'server' => 'server',
            'service' => 'service',
            default => class_basename($type),
        };
    }

    /**
     * Perform the lease mutation plus its history row. Caller holds the
     * row lock and runs inside the wrapping transaction.
     */
    private function lease(HostingAccount $account, IpAddress $ip, string $notes): IpAddress
    {
        $snapshot = json_encode($ip->getAttributes());

        $ip->assigned_to_type = HostingAccount::class;
        $ip->assigned_to_id = $account->id;
        $ip->type = 'assigned';
        $ip->save();

        $this->writeHistory(
            $ip,
            'assigned',
            null,
            null,
            HostingAccount::class,
            $account->id,
            $snapshot,
            $notes,
        );

        return $ip;
    }

    private function writeHistory(
        IpAddress $ip,
        string $action,
        ?string $previousType,
        ?int $previousId,
        ?string $newType,
        ?int $newId,
        string $snapshot,
        string $notes,
    ): void {
        IpAllocationHistory::create([
            'ip_address_id' => $ip->id,
            'action' => $action,
            'previous_assigned_to_type' => $previousType,
            'previous_assigned_to_id' => $previousId,
            'new_assigned_to_type' => $newType,
            'new_assigned_to_id' => $newId,
            'changed_by_user_id' => auth()->id(),
            'ip_address_snapshot' => $snapshot,
            'changed_at' => now(),
            'notes' => $notes,
        ]);
    }
}
