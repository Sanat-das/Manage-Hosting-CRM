<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\NoAvailableIpException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Device;
use App\Models\HostingAccount;
use App\Models\InventoryItem;
use App\Models\IpAddress;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\IpAssignmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class IpAssignmentPopupController extends Controller
{
    /**
     * Owner aliases accepted by the popup, mirroring IpAddressController.
     *
     * @var array<string, class-string<Model>>
     */
    private const ASSIGNABLE_OWNERS = [
        'hosting_account' => HostingAccount::class,
        'device' => Device::class,
        'server' => Server::class,
        'inventory_item' => InventoryItem::class,
        'customer' => Customer::class,
        'service_instance' => ServiceInstance::class,
    ];

    /**
     * Real gate for each target owner. The popup routes only carry the
     * ip-addresses.view gate, so every write re-checks the owner permission.
     *
     * @var array<string, string>
     */
    private const OWNER_PERMISSIONS = [
        'hosting_account' => 'hosting.edit',
        'server' => 'hosting.manage',
        'device' => 'devices.manage',
        'inventory_item' => 'devices.manage',
        'customer' => 'ip-addresses.manage',
        'service_instance' => 'ip-addresses.manage',
    ];

    public function __construct(private readonly IpAssignmentService $service) {}

    public function available(Request $request): JsonResponse
    {
        $mode = $request->query('mode') === 'link' ? 'link' : 'assign';
        $limit = max(10, min(100, (int) $request->query('limit', 100)));

        $ownerType = $request->query('owner_type');
        $ownerAlias = is_string($ownerType) && array_key_exists($ownerType, self::ASSIGNABLE_OWNERS)
            ? $ownerType
            : null;
        $rawOwnerId = $request->query('owner_id');
        $ownerId = $rawOwnerId !== null && ctype_digit((string) $rawOwnerId) ? (int) $rawOwnerId : null;

        $ownerMorphs = [];
        if ($ownerAlias !== null && $ownerId !== null) {
            $ownerMorphs = array_values(array_unique([self::ASSIGNABLE_OWNERS[$ownerAlias], $ownerAlias]));
        }

        $rawSubnetId = $request->query('subnet_id');
        $subnetId = $rawSubnetId !== null && ctype_digit((string) $rawSubnetId) ? (int) $rawSubnetId : null;

        $rawVlanId = $request->query('vlan_id');
        $vlanId = $rawVlanId !== null && ctype_digit((string) $rawVlanId) ? (int) $rawVlanId : null;

        $query = $this->availableIpQuery($subnetId, null, $mode, $ownerMorphs, $ownerId, $vlanId);

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $query) use ($like): void {
                $query->where('ip_address', 'like', $like)
                    ->orWhereHas('subnet', fn (Builder $subnet) => $subnet
                        ->where('subnet_cidr', 'like', $like)
                        ->orWhere('name', 'like', $like));
            });
        }

        $addresses = $query->orderBy('id')->limit($limit)->get([
            'id', 'ip_address', 'ip_version', 'type', 'subnet_id', 'ptr_record',
        ]);

        return response()->json([
            'results' => $addresses->map(fn (IpAddress $ip): array => [
                'id' => $ip->id,
                'ip_address' => $ip->ip_address,
                'ip_version' => $ip->ip_version,
                'type' => $ip->type,
                'type_label' => ucfirst(str_replace('_', ' ', $ip->type ?? 'available')),
                'subnet_cidr' => $ip->subnet?->subnet_cidr,
                'subnet_name' => $ip->subnet?->name,
                'network_type' => $ip->subnet?->network_type,
                'ptr_record' => $ip->ptr_record,
                'vlan_name' => $ip->subnet?->vlan?->name,
                'vlan_tag' => $ip->subnet?->vlan?->vlan_id,
            ])->all(),
            'has_more' => $addresses->count() >= $limit,
        ]);
    }

    public function assign(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'owner_type' => ['required', 'string', 'in:'.implode(',', array_keys(self::ASSIGNABLE_OWNERS))],
            'owner_id' => ['required', 'integer'],
            'ip_address_ids' => ['required', 'array', 'min:1', 'max:50'],
            'ip_address_ids.*' => ['integer', 'exists:ip_addresses,id'],
            'primary_ip_id' => ['nullable', 'integer', 'exists:ip_addresses,id'],
        ]);

        $this->authorizeOwner($validated['owner_type']);

        /** @var class-string<Model> $ownerClass */
        $ownerClass = self::ASSIGNABLE_OWNERS[$validated['owner_type']];
        $owner = $ownerClass::query()->findOrFail((int) $validated['owner_id']);

        $assigned = [];
        $assignedAddresses = [];
        $failed = [];

        foreach ($validated['ip_address_ids'] as $ipId) {
            $ip = IpAddress::query()->find((int) $ipId);

            if ($ip === null) {
                $failed[] = ['id' => (int) $ipId, 'message' => "IP address {$ipId} does not exist."];

                continue;
            }

            try {
                $this->service->assignToOwner($ip, $owner);
                $assigned[] = $ip->ip_address;
                $assignedAddresses[(int) $ip->getKey()] = $ip->ip_address;
            } catch (RuntimeException|InvalidArgumentException $exception) {
                $failed[] = ['id' => (int) $ip->getKey(), 'message' => $exception->getMessage()];
            } catch (Throwable $exception) {
                $failed[] = ['id' => (int) $ip->getKey(), 'message' => $exception->getMessage()];
            }
        }

        $primaryIpId = $validated['primary_ip_id'] ?? null;
        if ($validated['owner_type'] === 'server'
            && $primaryIpId !== null
            && isset($assignedAddresses[(int) $primaryIpId])) {
            $owner->update(['ip_address' => $assignedAddresses[(int) $primaryIpId]]);
        }

        return response()->json([
            'ok' => $assigned !== [],
            'assigned' => $assigned,
            'failed' => $failed,
            'message' => $assigned !== []
                ? sprintf('Assigned %d IP address(es).', count($assigned))
                : 'None of the selected IPs could be assigned.',
        ]);
    }

    public function pull(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'owner_type' => ['required', 'string', 'in:'.implode(',', array_keys(self::ASSIGNABLE_OWNERS))],
            'owner_id' => ['required', 'integer'],
            'count' => ['nullable', 'integer', 'min:1', 'max:10'],
            'subnet_id' => ['nullable', 'integer'],
            'network_type' => ['nullable', 'string', 'max:50'],
            'vlan_id' => ['nullable', 'integer'],
        ]);

        $this->authorizeOwner($validated['owner_type']);

        /** @var class-string<Model> $ownerClass */
        $ownerClass = self::ASSIGNABLE_OWNERS[$validated['owner_type']];
        $owner = $ownerClass::query()->findOrFail((int) $validated['owner_id']);

        $count = (int) ($validated['count'] ?? 1);
        $subnetId = isset($validated['subnet_id']) ? (int) $validated['subnet_id'] : null;
        $networkType = $validated['network_type'] ?? null;
        $rawVlanId = $validated['vlan_id'] ?? null;
        $vlanId = $rawVlanId !== null && ctype_digit((string) $rawVlanId) ? (int) $rawVlanId : null;

        $assigned = [];
        $failed = [];

        try {
            if ($owner instanceof HostingAccount) {
                if ($vlanId !== null) {
                    $candidates = $this->availableIpQuery($subnetId, $networkType, 'assign', [], null, $vlanId)
                        ->orderBy('id')
                        ->limit($count)
                        ->pluck('id');
                    $addresses = collect();

                    foreach ($candidates as $candidateId) {
                        try {
                            $addresses->push($this->service->assignSpecific($owner, (int) $candidateId));
                        } catch (NoAvailableIpException) {
                            break;
                        }
                    }

                    if ($addresses->isEmpty()) {
                        throw new NoAvailableIpException('No available IP address found in the requested scope.');
                    }
                } else {
                    $addresses = $this->service->assignNextAvailableMany($owner, $count, $subnetId, null, $networkType);
                }

                foreach ($addresses as $ip) {
                    $assigned[] = $ip->ip_address;
                }
            } else {
                $addresses = $this->availableIpQuery($subnetId, $networkType, 'assign', [], null, $vlanId)
                    ->orderBy('id')
                    ->limit($count)
                    ->get();

                foreach ($addresses as $ip) {
                    try {
                        $this->service->assignToOwner($ip, $owner);
                        $assigned[] = $ip->ip_address;
                    } catch (RuntimeException|InvalidArgumentException $exception) {
                        $failed[] = ['id' => $ip->id, 'message' => $exception->getMessage()];
                    } catch (Throwable $exception) {
                        $failed[] = ['id' => $ip->id, 'message' => $exception->getMessage()];
                    }
                }

                if ($assigned === []) {
                    throw new NoAvailableIpException('No available IP address found in the requested scope.');
                }
            }
        } catch (NoAvailableIpException $exception) {
            return response()->json([
                'ok' => false,
                'assigned' => $assigned,
                'failed' => $failed,
                'message' => $exception->getMessage(),
            ]);
        }

        return response()->json([
            'ok' => $assigned !== [],
            'assigned' => $assigned,
            'failed' => $failed,
            'message' => sprintf('Pulled %d IP address(es).', count($assigned)),
        ]);
    }

    private function authorizeOwner(string $ownerType): void
    {
        $permission = self::OWNER_PERMISSIONS[$ownerType] ?? null;

        if ($permission === null) {
            abort(403);
        }

        abort_unless(auth()->user()?->can($permission) ?? false, 403);
    }

    /**
     * @param  list<string>  $ownerMorphs
     */
    private function availableIpQuery(
        ?int $subnetId = null,
        ?string $networkType = null,
        string $mode = 'assign',
        array $ownerMorphs = [],
        ?int $ownerId = null,
        ?int $vlanId = null,
    ): Builder {
        $query = IpAddress::query()->with([
            'subnet:id,name,subnet_cidr,network_type,vlan_id',
            'subnet.vlan:id,name,vlan_id',
        ]);

        if ($mode === 'link') {
            $query->where(function (Builder $query) use ($ownerMorphs, $ownerId): void {
                $query->whereNull('assigned_to_type');

                if ($ownerMorphs !== [] && $ownerId !== null) {
                    $query->orWhere(function (Builder $query) use ($ownerMorphs, $ownerId): void {
                        $query->whereIn('assigned_to_type', $ownerMorphs)
                            ->where('assigned_to_id', $ownerId);
                    });
                }
            });
        } else {
            $query->whereNull('assigned_to_type')->where('type', 'available');
        }

        if ($subnetId !== null) {
            $query->where('subnet_id', $subnetId);
        }
        if ($networkType !== null && $networkType !== '') {
            $query->whereHas('subnet', fn (Builder $subnet) => $subnet->where('network_type', $networkType));
        }
        if ($vlanId !== null) {
            $query->whereHas('subnet', fn (Builder $subnet) => $subnet->where('vlan_id', $vlanId));
        }

        return $query;
    }
}
