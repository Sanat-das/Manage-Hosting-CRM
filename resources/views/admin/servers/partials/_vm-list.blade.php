{{-- Merged provisioned-VM + live host inventory table (one row per provisioned VM).
     Vars: $server, $vm (ServerDetailViewModel|null), $vmInventory (array|null, controller-built),
     $panelAccounts (paginator|collection — kept for the vms_page pagination links),
     $hostingAccountsByOrder (array<int, array{id:int, host_name:string}> keyed by order_id, optional). --}}
@php
    $vm = $vm ?? null;
    $panelAccounts = $panelAccounts ?? collect();
    $inventory = (isset($vmInventory) && is_array($vmInventory)) ? $vmInventory : null;

    // The parent view supplies one entry per order so each VM can be tied to a
    // real hosting service. Missing map = no actions, never a dead click target.
    $hostingAccountsByOrder = (isset($hostingAccountsByOrder) && is_array($hostingAccountsByOrder)) ? $hostingAccountsByOrder : [];

    // Placeholder token is swapped for the selected row's account id in JS; no
    // new endpoint is introduced, only the existing module-action / show routes.
    $moduleActionUrl = route('admin.hosting.module-action', ['hostingAccount' => '__ACCOUNT_ID__']);
    $serviceShowUrl = route('admin.hosting.show', ['hostingAccount' => '__ACCOUNT_ID__']);
    $vmActionsAllowed = false;

    $rows = (is_array($inventory['rows'] ?? null)) ? array_values($inventory['rows']) : null;
    $unmatchedLive = (is_array($inventory['unmatchedLive'] ?? null)) ? array_values($inventory['unmatchedLive']) : [];
    $liveTotal = $inventory['liveTotal'] ?? null;
    $liveUnavailable = (bool) ($inventory['liveUnavailable'] ?? false);

    // Proxmox addresses a VM per node and its driver can destroy one; the
    // unrecorded-VM cleanup form is therefore Proxmox-only for now.
    $canDestroyUnmatched = (($server->server_type ?? $server->panel_type ?? '') === 'proxmox');
    // The per-row node key only exists on Proxmox host rows — the Node column
    // renders for Proxmox servers only.
    $isProxmox = (($server->server_type ?? $server->panel_type ?? '') === 'proxmox');

    // Transitional fallback until ServerController passes $vmInventory: map legacy
    // PanelAccount models to the display shape WITHOUT any live correlation
    // (hostMatch=false, live fields null). No external_id ↔ vmId matching here.
    if ($rows === null) {
        $fallbackList = $panelAccounts instanceof \Illuminate\Contracts\Pagination\Paginator
            ? collect($panelAccounts->items())
            : collect($panelAccounts);
        $rows = $fallbackList->map(function ($builtVm) {
            $serviceInstance = $builtVm->serviceInstance ?? null;
            $order = $serviceInstance?->order ?? null;
            $customer = $serviceInstance?->customer ?? null;
            $builtAt = $builtVm->provisioned_at ?? $builtVm->created_at ?? null;
            return [
                'vmName' => null,
                'username' => $builtVm->username ?? null,
                'orderId' => $order?->id ?? null,
                'externalId' => $builtVm->external_id ?? null,
                'externalIdShort' => null,
                'customerName' => $customer?->full_name ?? $customer?->user?->email ?? null,
                'orderNumber' => $order?->order_number ?? null,
                'orderStatus' => $order?->status ?? null,
                'orderUrl' => $order ? route('admin.orders.show', $order) : null,
                'provisionStatus' => $builtVm->status ?? null,
                'liveState' => null,
                'liveStateTheme' => null,
                'liveUptime' => null,
                'liveCpu' => null,
                'liveVcpu' => null,
                'liveMemoryAssigned' => null,
                'liveMemoryDemand' => null,
                'hostMatch' => false,
                'builtAtHuman' => $builtAt ? $builtAt->format('Y-m-d H:i') : null,
                'builtAtAbsolute' => $builtAt ? $builtAt->toDateTimeString() : null,
            ];
        })->all();
    }

    // listVms() MemoryAssigned/MemoryDemand are BYTES (Get-VM). Formatted
    // inline via the single source of truth ServerDetailViewModel::fmtBytes.

    // Live themes arrive pre-computed; allowlist so a host-derived value can never
    // leak into a class attribute. Same visual language as the old live table.
    $liveThemes = ['success', 'secondary', 'warning', 'info'];
@endphp
@can('hosting.edit')
    @php
        $vmActionsAllowed = true;
    @endphp
@endcan
@if($liveUnavailable)
    <p class="text-muted small mb-2"><i class="bi bi-cloud-slash me-1"></i>Live inventory unavailable — re-test to load host data.</p>
@endif
<div data-vm-list>
{{-- Compact, inline action toolbar. Every control stays disabled until a row is
     selected AND its order maps to a hosting account; Restart/Delete additionally
     require the exact host_name to be typed. --}}
<div class="d-flex flex-wrap align-items-center mb-2 gap-2" data-vm-toolbar
     data-actions-allowed="{{ $vmActionsAllowed ? '1' : '0' }}"
     data-action-template="{{ $moduleActionUrl }}"
     data-service-template="{{ $serviceShowUrl }}">
    <span class="small fw-semibold text-nowrap">VM actions</span>
    <span class="small text-muted" style="font-size:var(--text-xs);" data-vm-toolbar-target>Select a VM below to enable actions.</span>

    @can('hosting.edit')
        <form method="POST" action="{{ route('admin.hosting.module-action', ['hostingAccount' => '__ACCOUNT_ID__']) }}" class="d-inline-flex" data-vm-action-form data-vm-action="start">
            @csrf
            <input type="hidden" name="module_slug" value="{{ $server->server_type }}">
            <input type="hidden" name="action" value="start">
            <button type="submit" class="btn btn-sm btn-outline-success btn-icon" data-vm-action-submit disabled
                    title="Select a VM below to enable actions." aria-label="Start selected VM"><i class="bi bi-play-fill"></i></button>
        </form>

        <form method="POST" action="{{ route('admin.hosting.module-action', ['hostingAccount' => '__ACCOUNT_ID__']) }}" class="d-inline-flex" data-vm-action-form data-vm-action="stop">
            @csrf
            <input type="hidden" name="module_slug" value="{{ $server->server_type }}">
            <input type="hidden" name="action" value="stop">
            <button type="submit" class="btn btn-sm btn-outline-warning btn-icon" data-vm-action-submit disabled
                    title="Select a VM below to enable actions." aria-label="Stop selected VM"><i class="bi bi-stop-fill"></i></button>
        </form>

        <form method="POST" action="{{ route('admin.hosting.module-action', ['hostingAccount' => '__ACCOUNT_ID__']) }}" class="d-inline-flex align-items-center gap-1" data-vm-action-form data-vm-action="restart">
            @csrf
            <input type="hidden" name="module_slug" value="{{ $server->server_type }}">
            <input type="hidden" name="action" value="restart">
            <input type="text" name="confirm" class="form-control form-control-sm" style="width:14rem;"
                   placeholder="Type host name" autocomplete="off" data-vm-confirm aria-label="Type the host name to confirm restart">
            <button type="submit" class="btn btn-sm btn-outline-warning btn-icon" data-vm-action-submit disabled
                    title="Select a VM below to enable actions." aria-label="Restart selected VM"><i class="bi bi-arrow-clockwise"></i></button>
        </form>

        <form method="POST" action="{{ route('admin.hosting.module-action', ['hostingAccount' => '__ACCOUNT_ID__']) }}" class="d-inline-flex align-items-center gap-1" data-vm-action-form data-vm-action="delete">
            @csrf
            <input type="hidden" name="module_slug" value="{{ $server->server_type }}">
            <input type="hidden" name="action" value="delete">
            <input type="text" name="confirm" class="form-control form-control-sm" style="width:14rem;"
                   placeholder="Type host name" autocomplete="off" data-vm-confirm aria-label="Type the host name to confirm delete">
            <button type="submit" class="btn btn-sm btn-outline-danger btn-icon" data-vm-action-submit disabled
                    title="Select a VM below to enable actions." aria-label="Terminate selected VM"><i class="bi bi-trash3"></i></button>
        </form>
    @else
        @foreach ([['start', 'bi-play-fill', 'Start', 'success'], ['stop', 'bi-stop-fill', 'Stop', 'warning'], ['restart', 'bi-arrow-clockwise', 'Restart', 'warning'], ['delete', 'bi-trash3', 'Terminate', 'danger']] as $vmDisabledAction)
            <button type="button" class="btn btn-sm btn-outline-{{ $vmDisabledAction[3] }} btn-icon" disabled
                    title="You need the hosting.edit permission to manage VMs." aria-label="{{ $vmDisabledAction[2] }} selected VM"><i class="bi {{ $vmDisabledAction[1] }}"></i></button>
        @endforeach
    @endcan

    <a href="#" class="btn btn-sm btn-outline-secondary btn-icon" data-vm-open-service aria-disabled="true"
       title="Select a VM with a linked hosting service to open its service." aria-label="Open service for selected VM"><i class="bi bi-box-arrow-up-right"></i></a>
</div>
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
        <caption class="visually-hidden">Provisioned virtual machines correlated with live host state</caption>
        <thead>
            <tr>
                <th>VM</th><th>VMId</th><th>Customer / Order</th><th>Provisioning</th><th>Live state</th><th>Uptime</th><th>CPU / RAM</th><th>Built at</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                @php
                    $r = is_array($row) ? $row : (array) $row;
                    $rowVmName = $r['vmName'] ?? null;
                    $rowUsername = $r['username'] ?? null;
                    $rowLabel = $rowVmName ?: ($rowUsername ?: '—');
                    $rowExternalId = $r['externalId'] ?? null;
                    $rowExternalIdShort = $r['externalIdShort'] ?? ($rowExternalId ? mb_substr((string) $rowExternalId, 0, 8) : null);
                    if ($rowExternalIdShort === '—') $rowExternalIdShort = null;
                    $rowHostMatch = (bool) ($r['hostMatch'] ?? false);
                    $rowHostPresence = $r['hostPresence'] ?? ($rowHostMatch ? 'matched' : 'missing');
                    $rowAbsentLabel = $r['absentLabel'] ?? 'not on host';
                    $rowTheme = strtolower((string) ($r['liveStateTheme'] ?? ''));
                    $rowTheme = in_array($rowTheme, $liveThemes, true) ? $rowTheme : 'info';
                    $rowCpu = $r['liveCpu'] ?? null;
                    $rowVcpu = $r['liveVcpu'] ?? null;
                    $rowMem = $r['liveMemoryAssigned'] ?? null;
                    $rowProvision = $r['provisionStatus'] ?? null;
                    $rowOrderUrl = $r['orderUrl'] ?? null;
                    $rowBuiltHuman = $r['builtAtHuman'] ?? null;
                    $rowBuiltAbsolute = $r['builtAtAbsolute'] ?? null;

                    // The presenter supplies orderId; older/legacy rows may not.
                    $rowOrderKey = isset($r['orderId']) && is_numeric($r['orderId']) ? (int) $r['orderId'] : null;
                    $rowAccount = ($rowOrderKey !== null && isset($hostingAccountsByOrder[$rowOrderKey]) && is_array($hostingAccountsByOrder[$rowOrderKey]))
                        ? $hostingAccountsByOrder[$rowOrderKey]
                        : null;
                    $rowAccountId = $rowAccount['id'] ?? null;
                    $rowAccountHost = $rowAccount['host_name'] ?? null;

                    // Detail-only fields: render only what the inventory actually carries.
                    $rowMemDemand = $r['liveMemoryDemand'] ?? null;
                    $rowVhdPath = $r['vhdPath'] ?? null;
                    $rowSwitch = $r['switchName'] ?? null;
                    $rowNode = $r['node'] ?? null;
                    $rowTemplate = $r['template'] ?? null;
                    $rowCustomer = $r['customerName'] ?? null;
                    $rowOrderNumber = $r['orderNumber'] ?? null;
                    $rowDetailId = 'vm-detail-'.$loop->index;
                @endphp
                <tr>
                    <td>
                        <div class="d-flex align-items-start gap-2">
                            <input class="form-check-input mt-1 flex-shrink-0" type="radio"
                                   name="vmSelect_{{ $server->id ?? 'new' }}" value="{{ $loop->index }}"
                                   data-vm-select data-account-id="{{ $rowAccountId ?? '' }}"
                                   data-host-name="{{ $rowAccountHost ?? '' }}" data-vm-label="{{ $rowLabel }}"
                                   aria-label="Select {{ $rowLabel }} for VM actions"
                                   title="{{ $rowAccountId ? 'Select this VM for actions' : 'No linked hosting service for this VM' }}">
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-icon flex-shrink-0" data-vm-expand
                                    aria-expanded="false" aria-controls="{{ $rowDetailId }}"
                                    title="Show VM configuration" aria-label="Show VM configuration for {{ $rowLabel }}"><i class="bi bi-chevron-right"></i></button>
                            <div class="flex-fill">
                                <strong>{{ $rowLabel }}</strong>
                                @if($rowUsername && $rowVmName && $rowUsername !== $rowVmName)
                                    <div class="text-muted small">Panel username: {{ $rowUsername }}</div>
                                @endif
                            </div>
                        </div>
                    </td>
                    <td>
                        @if($rowExternalIdShort)
                            <span class="font-monospace small text-nowrap" title="{{ $rowExternalId ?? $rowExternalIdShort }}">{{ $rowExternalIdShort }}</span>@if($rowExternalId)<button type="button" class="btn btn-sm btn-link p-0 ms-1 copy-btn" data-copy="{{ $rowExternalId }}" aria-label="Copy full VMId" title="Copy full VMId"><i class="bi bi-clipboard"></i></button>@endif
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td class="small">
                        <div class="text-break">{{ $r['customerName'] ?? '—' }}</div>
                        @if($rowOrderUrl)
                            <a href="{{ $rowOrderUrl }}" class="text-muted small text-nowrap">{{ $r['orderNumber'] ?? '—' }} · {{ $r['orderStatus'] ?? '—' }}</a>
                        @endif
                    </td>
                    <td>
                        @if($rowProvision !== null && $rowProvision !== '')
                            <x-adminlte.partials.status-badge :status="$rowProvision" />
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td>
                        @if($rowHostMatch)
                            <span class="badge text-bg-{{ $rowTheme }}" style="font-size:var(--text-xs);">{{ $r['liveState'] ?? '—' }}</span>
                        @elseif($rowHostPresence === 'absent')
                            <span class="badge text-bg-secondary border fw-normal">{{ $rowAbsentLabel }}</span>
                        @else
                            <span class="badge text-bg-warning" style="font-size:var(--text-xs);"><i class="bi bi-exclamation-triangle me-1"></i>not found on host</span>
                        @endif
                    </td>
                    <td class="text-muted small text-nowrap">{{ $rowHostMatch ? ($r['liveUptime'] ?: '—') : '—' }}</td>
                    <td class="small">
                        @if($rowHostMatch)
                            <span class="text-nowrap">{{ ($rowCpu !== null && $rowCpu !== '') ? $rowCpu.'%' : '—' }}@if($rowVcpu !== null && $rowVcpu !== '')<span class="text-muted"> · {{ $rowVcpu }} vCPU</span>@endif</span>
                            <div class="text-muted">{{ ($rowMem !== null && $rowMem !== '') ? \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($rowMem) : '—' }}</div>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td class="text-muted small text-nowrap"@if($rowBuiltAbsolute) title="{{ $rowBuiltAbsolute }}"@endif>{{ $rowBuiltHuman ?? '—' }}</td>
                </tr>
                <tr id="{{ $rowDetailId }}" data-vm-detail hidden>
                    <td colspan="8" class="p-0">
                        <div class="p-3" style="border-top:1px solid var(--color-border); background:var(--color-bg-subtle);">
                            <div class="text-muted text-uppercase fw-semibold mb-2" style="font-size:var(--text-xs); letter-spacing:var(--tracking-wide, 0.02em);">VM configuration</div>
                            <dl class="row g-2 mb-0 small">
                                <dt class="col-6 col-sm-3 text-muted">VMId</dt>
                                <dd class="col-6 col-sm-3 mb-0 font-monospace text-break">{{ $rowExternalId ?? $rowExternalIdShort ?? '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">Host</dt>
                                <dd class="col-6 col-sm-3 mb-0 text-break">{{ $rowAccountHost ?? '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">Live state</dt>
                                <dd class="col-6 col-sm-3 mb-0">
                                    @if($rowHostMatch)
                                        <span class="badge text-bg-{{ $rowTheme }}" style="font-size:var(--text-xs);">{{ $r['liveState'] ?? '—' }}</span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </dd>

                                <dt class="col-6 col-sm-3 text-muted">Uptime</dt>
                                <dd class="col-6 col-sm-3 mb-0">{{ $rowHostMatch ? (($r['liveUptime'] ?? null) ?: '—') : '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">vCPU</dt>
                                <dd class="col-6 col-sm-3 mb-0">{{ ($rowVcpu !== null && $rowVcpu !== '') ? $rowVcpu : '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">Memory assigned</dt>
                                <dd class="col-6 col-sm-3 mb-0">{{ ($rowMem !== null && $rowMem !== '') ? \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($rowMem) : '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">Memory demand</dt>
                                <dd class="col-6 col-sm-3 mb-0">{{ ($rowMemDemand !== null && $rowMemDemand !== '') ? \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($rowMemDemand) : '—' }}</dd>

                                @if($rowVhdPath !== null && $rowVhdPath !== '')
                                    <dt class="col-6 col-sm-3 text-muted">VHD path</dt>
                                    <dd class="col-6 col-sm-9 mb-0 font-monospace text-break">{{ $rowVhdPath }}</dd>
                                @endif

                                @if($rowSwitch !== null && $rowSwitch !== '')
                                    <dt class="col-6 col-sm-3 text-muted">Switch</dt>
                                    <dd class="col-6 col-sm-9 mb-0">{{ $rowSwitch }}</dd>
                                @endif

                                @if($isProxmox)
                                    <dt class="col-6 col-sm-3 text-muted">Node</dt>
                                    <dd class="col-6 col-sm-3 mb-0">{{ ($rowNode !== null && $rowNode !== '') ? $rowNode : '—' }}</dd>
                                    <dt class="col-6 col-sm-3 text-muted">Template</dt>
                                    <dd class="col-6 col-sm-3 mb-0">{{ $rowTemplate ? 'template' : '—' }}</dd>
                                @endif

                                <dt class="col-6 col-sm-3 text-muted">Built at</dt>
                                <dd class="col-6 col-sm-3 mb-0"@if($rowBuiltAbsolute) title="{{ $rowBuiltAbsolute }}"@endif>{{ $rowBuiltHuman ?? '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">Customer</dt>
                                <dd class="col-6 col-sm-3 mb-0 text-break">{{ $rowCustomer ?? '—' }}</dd>

                                <dt class="col-6 col-sm-3 text-muted">Order</dt>
                                <dd class="col-6 col-sm-9 mb-0">
                                    @if($rowOrderUrl)
                                        <a href="{{ $rowOrderUrl }}" class="text-nowrap">{{ $rowOrderNumber ?? '—' }}</a>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </dd>
                            </dl>
                        </div>
                    </td>
                </tr>
            @empty
                <x-ui.empty-table-row :col-span="8" icon="bi bi-cpu" title="No VMs built on this hypervisor yet." message="Order a Windows VPS - Hyper-V product to provision one." />
            @endforelse
        </tbody>
    </table>
</div>
{{-- /data-vm-list — toolbar and table share one JS scope. --}}
</div>
@if($panelAccounts instanceof \Illuminate\Contracts\Pagination\Paginator)
    <div class="mt-3">{{ $panelAccounts->appends(request()->query())->links() }}</div>
@endif
@if(! $liveUnavailable)
    @if(count($unmatchedLive) > 0)
        <details class="mt-3">
            <summary class="small text-muted" style="cursor:pointer; font-size:var(--text-sm);">On host, not provisioned ({{ count($unmatchedLive) }})</summary>
            <div class="table-responsive mt-2">
                <table class="table table-sm align-middle mb-0">
                    <caption class="visually-hidden">Host virtual machines with no matching provisioned record</caption>
                    <thead>
                        <tr>
                            <th>Name</th><th>VMId</th><th>State</th><th>Uptime</th><th>CPU</th><th>Memory</th><th>Switch</th>
                            @if($isProxmox)<th>Node</th>@endif
                            @if($canDestroyUnmatched)<th class="text-end">Actions</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($unmatchedLive as $live)
                            @php
                                $lv = is_array($live) ? $live : (array) $live;
                                $lvTheme = strtolower((string) ($lv['stateTheme'] ?? ''));
                                $lvTheme = in_array($lvTheme, $liveThemes, true) ? $lvTheme : 'info';
                                $lvVmId = $lv['vmId'] ?? null;
                                $lvVmIdShort = $lv['vmIdShort'] ?? ($lvVmId ? mb_substr((string) $lvVmId, 0, 8) : null);
                                if ($lvVmIdShort === '—') $lvVmIdShort = null;
                                $lvCpu = $lv['cpuUsage'] ?? null;
                                $lvVcpu = $lv['processorCount'] ?? null;
                                $lvMemAssigned = $lv['memoryAssigned'] ?? null;
                                $lvMemDemand = $lv['memoryDemand'] ?? null;
                                $lvNode = trim((string) ($lv['node'] ?? ''));
                                $lvTemplate = (bool) ($lv['template'] ?? false);
                            @endphp
                            <tr>
                                <td><strong>{{ $lv['name'] ?? '—' }}</strong></td>
                                <td>
                                    @if($lvVmIdShort)
                                        <span class="font-monospace small text-nowrap" title="{{ $lvVmId ?? $lvVmIdShort }}">{{ $lvVmIdShort }}</span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td><span class="badge text-bg-{{ $lvTheme }}" style="font-size:var(--text-xs);">{{ $lv['state'] ?? '—' }}</span></td>
                                <td class="text-muted small text-nowrap">{{ $lv['uptime'] ?? '—' }}</td>
                                <td class="small text-nowrap">{{ ($lvCpu !== null && $lvCpu !== '') ? $lvCpu.'%' : '—' }}@if($lvVcpu !== null && $lvVcpu !== '')<span class="text-muted"> · {{ $lvVcpu }} vCPU</span>@endif</td>
                                <td class="small text-nowrap">{{ ($lvMemAssigned !== null && $lvMemAssigned !== '') ? \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($lvMemAssigned) : '—' }}@if($lvMemDemand !== null && $lvMemDemand !== '' && $lvMemDemand != $lvMemAssigned)<span class="text-muted"> · demand {{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($lvMemDemand) }}</span>@endif</td>
                                <td class="text-muted small">{{ $lv['switchName'] ?: '—' }}</td>
                                @if($isProxmox)
                                    <td>@if($lvNode !== '')<span class="badge text-bg-secondary border fw-normal" style="font-size:var(--text-xs);">{{ $lvNode }}</span>@else<span class="text-muted">—</span>@endif</td>
                                @endif
                                @if($canDestroyUnmatched)
                                    <td class="text-end">
                                        @if($lvTemplate)
                                            <span class="badge text-bg-secondary border fw-normal">template</span>
                                        @elseif($lvVmId !== null && $lvVmId !== '' && $lvNode !== '')
                                            <form method="POST" action="{{ route('admin.servers.vms.destroy', [$server, $lvVmId]) }}"
                                                  class="d-inline-flex gap-1 align-items-center" data-vm-destroy-form
                                                  data-confirm-expected="{{ $lvVmId }}">
                                                @csrf
                                                <input type="hidden" name="node" value="{{ $lvNode }}">
                                                <input type="text" name="confirm" class="form-control form-control-sm"
                                                       style="width:110px;" placeholder="Type {{ $lvVmId }}"
                                                       autocomplete="off" required
                                                       aria-label="Type VMID {{ $lvVmId }} to confirm destroying this VM">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" disabled
                                                        title="Destroy this unrecorded VM on the host">Destroy</button>
                                            </form>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @elseif($liveTotal !== null)
        <p class="text-muted small mb-0 mt-3">All {{ $liveTotal }} host VMs are matched to provisioned records.</p>
    @endif
@endif
{{-- Scoped, dependency-free behaviour for this table only. Re-rendering the
     partial binds each scope once; no global listeners and no new endpoints. --}}
<script>
(function () {
    document.querySelectorAll('[data-vm-list]').forEach(function (scope) {
        if (scope.dataset.vmListBound === '1') { return; }
        scope.dataset.vmListBound = '1';

        var toolbar = scope.querySelector('[data-vm-toolbar]');
        if (!toolbar) { return; }

        var actionTemplate = toolbar.getAttribute('data-action-template') || '';
        var serviceTemplate = toolbar.getAttribute('data-service-template') || '';

        function refresh() {
            var selected = scope.querySelector('[data-vm-select]:checked');
            var allowed = toolbar.getAttribute('data-actions-allowed') === '1';
            var accountId = selected ? (selected.getAttribute('data-account-id') || '') : '';
            var hostName = selected ? (selected.getAttribute('data-host-name') || '') : '';
            var label = selected ? (selected.getAttribute('data-vm-label') || '') : '';
            var hasAccount = accountId !== '';
            var reason = !hasAccount
                ? 'This VM has no linked hosting service.'
                : 'You need the hosting.edit permission to manage VMs.';

            var target = toolbar.querySelector('[data-vm-toolbar-target]');
            if (target) {
                target.textContent = hasAccount
                    ? label + ' · ' + hostName
                    : (label ? label + ' — no linked service' : 'Select a VM below to enable actions.');
            }

            scope.querySelectorAll('[data-vm-action-form]').forEach(function (form) {
                var action = form.getAttribute('data-vm-action');
                var button = form.querySelector('[data-vm-action-submit]');
                var confirmInput = form.querySelector('[data-vm-confirm]');
                var canEnable = allowed && hasAccount;
                var needsConfirm = action === 'restart' || action === 'delete';

                if (needsConfirm && confirmInput) {
                    var typed = (confirmInput.value || '').trim();
                    var matched = typed !== '' && typed === hostName;
                    button.disabled = !canEnable || !matched;
                    button.title = !canEnable
                        ? reason
                        : (matched ? 'Run ' + action + ' on ' + label + '.' : 'Type ' + hostName + ' exactly to enable ' + action + '.');
                } else {
                    button.disabled = !canEnable;
                    button.title = canEnable ? 'Run ' + action + ' on ' + label + '.' : reason;
                }

                form.action = hasAccount
                    ? actionTemplate.replace('__ACCOUNT_ID__', encodeURIComponent(accountId))
                    : actionTemplate;
            });

            var open = toolbar.querySelector('[data-vm-open-service]');
            if (open) {
                if (hasAccount) {
                    open.href = serviceTemplate.replace('__ACCOUNT_ID__', encodeURIComponent(accountId));
                    open.removeAttribute('aria-disabled');
                    open.title = 'Open service ' + hostName + '.';
                } else {
                    open.href = '#';
                    open.setAttribute('aria-disabled', 'true');
                    open.title = 'Select a VM with a linked hosting service to open its service.';
                }
            }
        }

        scope.addEventListener('change', function (event) {
            if (event.target.matches('[data-vm-select]')) { refresh(); }
        });

        scope.addEventListener('input', function (event) {
            if (event.target.matches('[data-vm-confirm]')) { refresh(); }
        });

        scope.addEventListener('click', function (event) {
            var link = event.target.closest('[data-vm-open-service]');
            if (link && link.getAttribute('aria-disabled') === 'true') { event.preventDefault(); return; }

            var caret = event.target.closest('[data-vm-expand]');
            if (!caret) { return; }
            var detail = document.getElementById(caret.getAttribute('aria-controls'));
            if (!detail) { return; }
            var isOpen = caret.getAttribute('aria-expanded') === 'true';
            caret.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
            detail.hidden = isOpen;
            var icon = caret.querySelector('i');
            if (icon) {
                icon.classList.toggle('bi-chevron-right', isOpen);
                icon.classList.toggle('bi-chevron-down', !isOpen);
            }
        });

        refresh();
    });
})();
</script>
