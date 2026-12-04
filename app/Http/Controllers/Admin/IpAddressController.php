<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Device;
use App\Models\HostingAccount;
use App\Models\InventoryItem;
use App\Models\IpAddress;
use App\Models\IpAllocationHistory;
use App\Models\IpSubnet;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Vlan;
use App\Services\IpAssignmentService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class IpAddressController extends Controller
{
    /**
     * Short owner codes written before the FQCN normalization migration.
     * Kept so a missed writer cannot break the IPAM screens.
     *
     * @var array<string, class-string<Model>>
     */
    private const LEGACY_OWNER_TYPES = [
        'device' => Device::class,
        'server' => Server::class,
        'customer' => Customer::class,
        'service' => ServiceInstance::class,
    ];

    /**
     * Owner kinds the IPAM assign form may lease an address to.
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

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search'));

        $query = IpAddress::with(['subnet.vlan', 'subnet.datacenter', 'device:id,asset_tag']);
        if ($request->filled('subnet_id')) {
            $query->where('subnet_id', $request->query('subnet_id'));
        }
        if ($request->filled('vlan_id')) {
            $vlanId = $request->query('vlan_id');
            $query->whereHas('subnet', function ($q) use ($vlanId) {
                $q->where('vlan_id', $vlanId);
            });
        }
        if ($search !== '') {
            $q = $search;
            $query->where(function ($query) use ($q) {
                $query->where('ip_address', 'like', "%{$q}%")
                    ->orWhere('ptr_record', 'like', "%{$q}%")
                    ->orWhere('type', 'like', "%{$q}%")
                    ->orWhereHas('subnet', function ($sq) use ($q) {
                        $sq->where('subnet_cidr', 'like', "%{$q}%")
                            ->orWhere('name', 'like', "%{$q}%");
                    });
            });
        }
        $addresses = $query
            ->gridSort([
                'ip_address' => 'ip_address',
                'ip_version' => 'ip_version',
                'subnet' => 'subnet.subnet_cidr',
                'vlan' => function (Builder $q, string $dir): void {
                    $q->orderBy(IpSubnet::select('vlan_id')->whereColumn('ip_subnets.id', 'ip_addresses.subnet_id'), $dir);
                },
                'ptr_record' => 'ptr_record',
                'status' => 'type',
                'assigned_to' => 'assigned_to_id',
            ])
            ->orderByDesc('id')->paginate(30)->withQueryString();
        $subnets = IpSubnet::orderBy('subnet_cidr')->get();
        $vlans = Vlan::orderBy('vlan_id')->get();
        $ownerViews = $this->ownerViews($addresses);

        return view('admin.ip_addresses.index', compact('addresses', 'subnets', 'vlans', 'search', 'ownerViews'));
    }

    /**
     * Typeahead search over IP Manager addresses, used by the asset form's IP
     * picker. Matches the IP, PTR, notes and type as well as the owning
     * subnet's name/CIDR. A blank query returns an empty set without a query,
     * and results are capped and ordered like the device picker.
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $q = trim((string) ($validated['q'] ?? ''));
        if ($q === '') {
            return response()->json(['results' => []]);
        }

        $like = '%'.$q.'%';

        $addresses = IpAddress::query()
            ->with(['subnet:id,name,subnet_cidr,vlan_id', 'subnet.vlan:id,name,vlan_id', 'device:id,asset_tag'])
            ->where(function (Builder $query) use ($like): void {
                $query->where('ip_address', 'like', $like)
                    ->orWhere('ptr_record', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhere('type', 'like', $like)
                    ->orWhereHas('subnet', fn (Builder $subnet) => $subnet
                        ->where('name', 'like', $like)
                        ->orWhere('subnet_cidr', 'like', $like));
            })
            ->orderBy('ip_address')
            ->limit(20)
            ->get([
                'id', 'ip_address', 'type', 'assigned_to_type', 'subnet_id',
                'device_id', 'last_seen_at',
            ]);

        return response()->json([
            'results' => $addresses->map(fn (IpAddress $ip): array => [
                'id' => $ip->id,
                'label' => $this->searchResultLabel($ip),
                'meta' => $this->searchResultMeta($ip),
            ])->all(),
        ]);
    }

    /**
     * The label shown for an IP in the picker: the address, the owning subnet
     * name, and the subnet's VLAN when one is set. The VLAN uses the panel's
     * `name (vlan_id)` convention, falling back to `VLAN {vlan_id}` when the
     * name is blank; the segment is omitted when there is no subnet or VLAN.
     */
    private function searchResultLabel(IpAddress $ip): string
    {
        $label = $ip->subnet?->name
            ? $ip->ip_address.' — '.$ip->subnet->name
            : $ip->ip_address;

        $vlan = $ip->subnet?->vlan;

        if ($vlan === null) {
            return $label;
        }

        $vlanName = trim((string) $vlan->name);

        return $label.' · '.($vlanName !== '' ? $vlanName : 'VLAN '.$vlan->vlan_id).' ('.$vlan->vlan_id.')';
    }

    /**
     * The compact one-line summary shown under an IP's label in the picker.
     * Empty parts are dropped so a sparse address renders no stray bullets.
     */
    private function searchResultMeta(IpAddress $ip): string
    {
        $isDeviceAssigned = in_array($ip->assigned_to_type, ['device', Device::class], true)
            && $ip->device?->asset_tag !== null;

        $assignment = $ip->device?->asset_tag !== null
            ? 'Asset '.$ip->device->asset_tag
            : ($ip->is_assigned ? 'assigned' : '');

        $parts = array_filter([
            $isDeviceAssigned ? 'assigned' : (string) $ip->type,
            ! $isDeviceAssigned && $ip->status !== $ip->type ? (string) $ip->status : '',
            $assignment,
            $ip->last_seen_at !== null ? 'last seen '.$ip->last_seen_at->format('Y-m-d H:i') : '',
        ], fn (string $part): bool => trim($part) !== '');

        return implode(' · ', $parts);
    }

    public function create(): View
    {
        $subnets = IpSubnet::orderBy('subnet_cidr')->get();
        $devices = $this->deviceOptions();

        return view('admin.ip_addresses.create', compact('subnets', 'devices'));
    }

    public function store(Request $request, IpAssignmentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'subnet_id' => ['nullable', 'integer', 'exists:ip_subnets,id'],
            'ip_address' => ['required', 'string', 'max:45'],
            'ip_version' => ['sometimes', 'string', 'in:4,6'],
            'type' => ['sometimes', 'string', 'in:'.implode(',', IpAddress::TYPES)],
            'device_id' => ['nullable', 'integer', 'exists:devices,id', ...$this->deviceIdRules($service, null)],
            'ptr_record' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $validated['ip_version'] = $validated['ip_version'] ?? '4';
        $validated['type'] = $validated['type'] ?? 'available';
        $ipAddress = IpAddress::create($validated);

        if (($validated['device_id'] ?? null) !== null) {
            $service->assignToAsset($ipAddress, Device::findOrFail((int) $validated['device_id']));
        }

        return redirect()->route('admin.ip-addresses.index')->with('success', 'IP address created.');
    }

    public function show(IpAddress $ipAddress): View
    {
        $ipAddress->load(['subnet.vlan', 'subnet.datacenter', 'device']);

        $ownerViews = $this->ownerViews([$ipAddress]);
        $hostingAccounts = HostingAccount::with(['customer.user:id,first_name,last_name,company', 'product:id,name'])
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        $devices = Device::orderBy('asset_tag')->limit(200)->get(['id', 'asset_tag']);
        $servers = Server::orderBy('name')->limit(200)->get(['id', 'name']);
        $inventoryItems = InventoryItem::orderBy('name')->limit(200)->get(['id', 'name', 'asset_tag']);
        $customers = Customer::with('user:id,first_name,last_name,company')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        $serviceInstances = ServiceInstance::orderByDesc('id')->limit(200)->get(['id', 'domain', 'service_tag']);

        $vlans = Vlan::orderBy('vlan_id')
            ->get(['id', 'name', 'vlan_id'])
            ->map(fn ($v): array => [
                'value' => $v->id,
                'label' => ($v->name ?: 'VLAN '.$v->vlan_id).' ('.$v->vlan_id.')',
            ])
            ->all();

        $history = IpAllocationHistory::where('ip_address_id', $ipAddress->id)
            ->orderByDesc('changed_at')
            ->limit(20)
            ->get();

        return view('admin.ip_addresses.show', compact(
            'ipAddress', 'ownerViews', 'hostingAccounts', 'devices', 'servers',
            'inventoryItems', 'customers', 'serviceInstances', 'vlans', 'history',
        ));
    }

    public function edit(IpAddress $ipAddress): View
    {
        $ipAddress->load('device');
        $subnets = IpSubnet::orderBy('subnet_cidr')->get();
        $devices = $this->deviceOptions();
        $ownerViews = $this->ownerViews([$ipAddress]);

        return view('admin.ip_addresses.edit', compact('ipAddress', 'subnets', 'devices', 'ownerViews'));
    }

    public function update(Request $request, IpAddress $ipAddress, IpAssignmentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'subnet_id' => ['nullable', 'integer', 'exists:ip_subnets,id'],
            'ip_address' => ['sometimes', 'string', 'max:45'],
            'type' => ['sometimes', 'string', 'in:'.implode(',', IpAddress::TYPES)],
            'device_id' => ['nullable', 'integer', 'exists:devices,id', ...$this->deviceIdRules($service, $ipAddress)],
            'ptr_record' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $previousAssetId = $ipAddress->device_id;
        $ipAddress->update($validated);

        if (array_key_exists('device_id', $validated)) {
            $newAssetId = $validated['device_id'];

            if ($newAssetId !== null && (int) $newAssetId !== (int) $previousAssetId) {
                $service->assignToAsset($ipAddress, Device::findOrFail((int) $newAssetId));
            } elseif ($newAssetId === null && $previousAssetId !== null) {
                $service->releaseFromAsset($ipAddress);
            }
        }

        return redirect()->route('admin.ip-addresses.show', $ipAddress)->with('success', 'IP address updated.');
    }

    public function assign(Request $request, IpAddress $ipAddress, IpAssignmentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'owner' => ['nullable', 'string', 'max:120', 'regex:/^[a-z_]+:\d+$/'],
            'hosting_account_id' => ['nullable', 'integer', 'exists:hosting_accounts,id'],
        ]);

        $owner = $this->ownerFromAssignmentRequest($validated);

        if ($owner === null) {
            return back()->withErrors(['assign' => 'Select a valid owner to assign this IP to.'])->withInput();
        }

        if ($ipAddress->assigned_to_type !== null || $ipAddress->device_id !== null) {
            $current = $this->ownerViews([$ipAddress])->get($ipAddress->id);
            $description = $current['type_label'].' '.$current['name'];

            return back()->withErrors(['assign' => "IP {$ipAddress->ip_address} is already assigned to {$description}. Release it first."]);
        }

        if ($ipAddress->type !== 'available') {
            return back()->withErrors(['assign' => "IP {$ipAddress->ip_address} is not available for assignment."]);
        }

        try {
            $service->assignToOwner($ipAddress, $owner);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['assign' => $e->getMessage()]);
        }

        return redirect()->route('admin.ip-addresses.show', $ipAddress)->with('success', "IP {$ipAddress->ip_address} assigned to {$this->ownerDisplayName($owner)}. Status is now assigned.");
    }

    public function release(IpAddress $ipAddress, IpAssignmentService $service): RedirectResponse
    {
        if ($ipAddress->assigned_to_type === null && $ipAddress->device_id === null) {
            return back()->withErrors(['assign' => "IP {$ipAddress->ip_address} is not assigned."]);
        }

        $service->releaseFromOwner($ipAddress, 'Released via IPAM panel by '.(auth()->user()->email ?? 'admin'));

        return redirect()->route('admin.ip-addresses.show', $ipAddress)->with('success', "IP {$ipAddress->ip_address} released. Status is now available.");
    }

    public function destroy(IpAddress $ipAddress): RedirectResponse
    {
        if ($ipAddress->assigned_to_type !== null) {
            return back()->withErrors(['delete' => "Cannot delete IP {$ipAddress->ip_address} — it is currently assigned to ".class_basename($ipAddress->assigned_to_type)." #{$ipAddress->assigned_to_id}. Release it first."]);
        }

        $historyCount = IpAllocationHistory::where('ip_address_id', $ipAddress->id)->count();
        if ($historyCount > 0) {
            return redirect()->route('admin.ip-addresses.show', $ipAddress)->withErrors(['delete' => "Cannot delete — this IP has {$historyCount} allocation history record(s). The history is an append-only audit trail."]);
        }

        try {
            $ipAddress->delete();
        } catch (QueryException) {
            return redirect()->route('admin.ip-addresses.show', $ipAddress)->withErrors(['delete' => 'Cannot delete — this IP carries allocation history or another restrict constraint. The history is an append-only audit trail.']);
        }

        return redirect()->route('admin.ip-addresses.index')->with('success', 'IP address deleted.');
    }

    /**
     * Validation rule for the IP form's device_id select, shared by
     * store and update. The owner conflict wording comes from the assignment
     * service so both IP-linked forms agree. On store there is no existing
     * address to conflict with, so the check is a no-op.
     *
     * @return array<int, mixed>
     */
    private function deviceIdRules(IpAssignmentService $service, ?IpAddress $ip): array
    {
        return [
            function (string $attribute, mixed $value, Closure $fail) use ($service, $ip): void {
                if ($ip === null || $value === null || $value === '') {
                    return;
                }

                $conflict = $service->linkConflictMessage($ip, (int) $value);

                if ($conflict !== null) {
                    $fail($conflict);
                }
            },
        ];
    }

    /**
     * Devices offered for IP linkage (id + asset_tag), capped like the
     * hosting asset context so the select stays reasonable on large inventories.
     *
     * @return Collection<int, Device>
     */
    private function deviceOptions(): Collection
    {
        return Device::query()
            ->orderBy('asset_tag')
            ->limit(200)
            ->get(['id', 'asset_tag']);
    }

    /**
     * Resolve display metadata for every owner referenced by the given IPs.
     * Loads one batch per owner class instead of one query per row, so the
     * paginated index stays flat. Legacy short codes are mapped to their FQCN
     * and a legacy device_id is used only when no morph owner resolves.
     *
     * @param  iterable<IpAddress>  $addresses
     * @return SupportCollection<int, array{type_label: string, badge: string, icon: string, name: string, id: ?int, url: ?string, details: array<int, string>, kind: string}>
     */
    private function ownerViews(iterable $addresses): SupportCollection
    {
        $registry = $this->ownerRegistry();
        $refs = [];
        $idsByClass = [];

        foreach ($addresses as $ip) {
            $type = $ip->assigned_to_type;
            $id = $ip->assigned_to_id !== null ? (int) $ip->assigned_to_id : null;
            $class = $this->ownerClassForType($type, $registry);

            // Dual-written device rows may carry only the legacy pointer.
            if ($class === null && $ip->device_id !== null) {
                $class = Device::class;
                $id = (int) $ip->device_id;
            }

            $refs[$ip->getKey()] = ['class' => $class, 'id' => $id, 'type' => $type];

            if ($class !== null && $id !== null) {
                $idsByClass[$class][$id] = $id;
            }
        }

        /** @var array<string, SupportCollection<int, Model>> $active */
        $active = [];
        /** @var array<string, SupportCollection<int, Model>> $trashed */
        $trashed = [];

        foreach ($idsByClass as $class => $ids) {
            $query = $class::query()->with($registry[$class]['with'] ?? []);
            $active[$class] = (clone $query)->whereKey($ids)->get()->keyBy('id');

            if ($this->usesSoftDeletes($class)) {
                $trashed[$class] = $query->withTrashed()->onlyTrashed()->whereKey($ids)->get()->keyBy('id');
            }
        }

        $views = new SupportCollection;
        foreach ($refs as $ipKey => $ref) {
            $views->put($ipKey, $this->buildOwnerView($ref, $registry, $active, $trashed));
        }

        return $views;
    }

    /**
     * Display metadata for the owner classes the IPAM screens can render.
     * Only classes listed here are instantiated, so an unknown stored type
     * degrades to a placeholder instead of a dynamic class lookup.
     *
     * @return array<string, array{label: string, badge: string, icon: string, route: string, with: array<int, string>, name: Closure, details: Closure}>
     */
    private function ownerRegistry(): array
    {
        return [
            HostingAccount::class => [
                'label' => 'HostingAccount',
                'badge' => 'text-bg-primary',
                'icon' => 'bi bi-globe2 me-1',
                'route' => 'admin.hosting.show',
                'with' => ['customer.user:id,first_name,last_name,company', 'product:id,name'],
                'name' => fn (Model $owner): string => trim((string) ($owner->host_domain ?? '')) !== ''
                    ? (string) $owner->host_domain
                    : 'Hosting account #'.$owner->getKey(),
                'details' => function (Model $owner): array {
                    $details = [];
                    if ($owner->customer !== null) {
                        $details[] = $owner->customer->full_name;
                    }
                    if ($owner->product !== null) {
                        $details[] = $owner->product->name;
                    }

                    return $details;
                },
            ],
            Device::class => [
                'label' => 'Device',
                'badge' => 'text-bg-secondary',
                'icon' => 'bi bi-hdd-stack me-1',
                'route' => 'admin.devices.show',
                'with' => [],
                'name' => fn (Model $owner): string => trim((string) ($owner->asset_tag ?? '')) !== ''
                    ? (string) $owner->asset_tag
                    : 'Device #'.$owner->getKey(),
                'details' => fn (Model $owner): array => [],
            ],
            Server::class => [
                'label' => 'Server',
                'badge' => 'text-bg-info',
                'icon' => 'bi bi-server me-1',
                'route' => 'admin.servers.show',
                'with' => [],
                'name' => fn (Model $owner): string => trim((string) ($owner->name ?? '')) !== ''
                    ? (string) $owner->name
                    : 'Server #'.$owner->getKey(),
                'details' => fn (Model $owner): array => [],
            ],
            InventoryItem::class => [
                'label' => 'InventoryItem',
                'badge' => 'text-bg-success',
                'icon' => 'bi bi-box-seam me-1',
                'route' => 'admin.inventory-items.show',
                'with' => [],
                'name' => fn (Model $owner): string => trim((string) ($owner->name ?? '')) !== ''
                    ? (string) $owner->name
                    : (trim((string) ($owner->asset_tag ?? '')) !== '' ? (string) $owner->asset_tag : 'Item #'.$owner->getKey()),
                'details' => fn (Model $owner): array => [],
            ],
            Customer::class => [
                'label' => 'Customer',
                'badge' => 'text-bg-warning',
                'icon' => 'bi bi-person-badge me-1',
                'route' => 'admin.customers.show',
                'with' => ['user:id,first_name,last_name,company'],
                'name' => fn (Model $owner): string => trim((string) $owner->full_name) !== ''
                    ? (string) $owner->full_name
                    : 'Customer #'.$owner->getKey(),
                'details' => fn (Model $owner): array => [],
            ],
            ServiceInstance::class => [
                'label' => 'ServiceInstance',
                'badge' => 'text-bg-primary',
                'icon' => 'bi bi-gear-wide-connected me-1',
                'route' => 'admin.service-instances.show',
                'with' => [],
                'name' => fn (Model $owner): string => trim((string) ($owner->domain ?? '')) !== ''
                    ? (string) $owner->domain
                    : (trim((string) ($owner->service_tag ?? '')) !== '' ? (string) $owner->service_tag : 'Service #'.$owner->getKey()),
                'details' => fn (Model $owner): array => [],
            ],
        ];
    }

    /**
     * Map a stored morph value to a renderable owner class. FQCNs pass through,
     * legacy short codes use the explicit map; everything else is unknown.
     *
     * @param  array<string, array<string, mixed>>  $registry
     */
    private function ownerClassForType(?string $type, array $registry): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        $class = self::LEGACY_OWNER_TYPES[$type] ?? $type;

        return array_key_exists($class, $registry) ? $class : null;
    }

    private function usesSoftDeletes(string $class): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($class), true);
    }

    /**
     * @param  array{class: ?string, id: ?int, type: ?string}  $ref
     * @param  array<string, array<string, mixed>>  $registry
     * @param  array<string, SupportCollection<int, Model>>  $active
     * @param  array<string, SupportCollection<int, Model>>  $trashed
     * @return array{type_label: string, badge: string, icon: string, name: string, id: ?int, url: ?string, details: array<int, string>, kind: string}
     */
    private function buildOwnerView(array $ref, array $registry, array $active, array $trashed): array
    {
        $class = $ref['class'];
        $id = $ref['id'];
        $meta = $class !== null ? ($registry[$class] ?? null) : null;

        if ($meta === null) {
            $type = $ref['type'];

            return [
                'type_label' => $type !== null && $type !== '' ? class_basename($type) : 'Owner',
                'badge' => 'text-bg-dark',
                'icon' => 'bi bi-question-circle me-1',
                'name' => 'Unknown owner',
                'id' => $id,
                'url' => null,
                'details' => [],
                'kind' => 'unknown',
            ];
        }

        $model = $id !== null && isset($active[$class]) ? $active[$class]->get($id) : null;

        if ($model === null) {
            $isDeleted = $id !== null && ($trashed[$class] ?? null)?->has($id) === true;

            return [
                'type_label' => $meta['label'],
                'badge' => 'text-bg-secondary',
                'icon' => $meta['icon'],
                'name' => $isDeleted ? 'Deleted '.$meta['label'].' #'.$id : 'Unknown '.$meta['label'].' #'.$id,
                'id' => $id,
                'url' => null,
                'details' => [],
                'kind' => $isDeleted ? 'deleted' : 'unknown',
            ];
        }

        $name = $meta['name']($model);

        return [
            'type_label' => $meta['label'],
            'badge' => $meta['badge'],
            'icon' => $meta['icon'],
            'name' => $name !== '' ? $name : $meta['label'].' #'.$model->getKey(),
            'id' => (int) $model->getKey(),
            'url' => Route::has($meta['route']) ? route($meta['route'], $model) : null,
            'details' => $meta['details']($model),
            'kind' => 'resolved',
        ];
    }

    /**
     * Resolve the owner selected by the IPAM assign form. The legacy
     * hosting_account_id field remains accepted by existing callers.
     *
     * @param  array<string, mixed>  $validated
     */
    private function ownerFromAssignmentRequest(array $validated): ?Model
    {
        $selector = $validated['owner'] ?? null;

        if (is_string($selector) && $selector !== '') {
            [$key, $id] = array_pad(explode(':', $selector, 2), 2, '');
            $class = self::ASSIGNABLE_OWNERS[$key] ?? null;

            if ($class !== null && ctype_digit($id)) {
                return $class::query()->find((int) $id);
            }

            return null;
        }

        if (! empty($validated['hosting_account_id'])) {
            return HostingAccount::query()->find((int) $validated['hosting_account_id']);
        }

        return null;
    }

    private function ownerDisplayName(Model $owner): string
    {
        $meta = $this->ownerRegistry()[$owner::class] ?? null;
        $label = $meta['label'] ?? class_basename($owner);
        $name = $meta !== null ? $meta['name']($owner) : class_basename($owner).' #'.$owner->getKey();

        return $label.' #'.$owner->getKey().' ('.$name.')';
    }
}
