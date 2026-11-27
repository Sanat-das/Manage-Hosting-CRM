@extends('adminlte::page')

@section('title', 'Server — '.$server->name)

@section('content_header')
    <x-ui.page-header title="{{ $server->name }}" subtitle="View server details" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Servers', 'url' => route('admin.servers.index')],
        ['label' => $server->name, 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    @php
        $displayType = $vm->displayType;
        $connStatus = $vm->connStatus;
        $connBadgeTheme = $vm->connBadgeTheme;
        $connDot = $vm->connDot;
        $isConnected = $vm->isConnected;
        $isPanel = $vm->isPanel;
        $isHyperv = $vm->isHyperv;
        $isProxmox = (($server->server_type ?? $server->panel_type ?? null) === 'proxmox');
        $proxmoxNodeCountRaw = $vm->hv['node_count'] ?? $vm->meta['node_count'] ?? null;
        $proxmoxNodeCount = is_numeric($proxmoxNodeCountRaw) ? (int) $proxmoxNodeCountRaw : null;
        $isVirtualization = in_array($server->server_type ?? $server->panel_type, ['hyperv','proxmox','virtualizor'], true);

        $showStaleStrip = (bool) ($vm->isStale ?? false) || $connStatus === 'failed';

        $fmtBytes = fn ($bytes) => \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($bytes);
        $ramUsedText = $fmtBytes($vm->ramUsed);
        $ramTotalText = $fmtBytes($vm->ramTotal);
        $ramPctText = $vm->ramPct === null ? '—' : (int) $vm->ramPct.'%';
        $storageUsedText = $fmtBytes($vm->storageUsed);
        $storageTotalText = $fmtBytes($vm->storageTotal);
        $storagePctText = $vm->storagePct === null ? '—' : (int) $vm->storagePct.'%';
        $cpuText = ($vm->logicalCpu !== null && (int) $vm->logicalCpu > 0) ? (int) $vm->logicalCpu.' vCPU' : '—';
        $loadText = is_numeric($vm->cpuLoadPercent) ? round((float) $vm->cpuLoadPercent, 1).'%' : '—';
        $uptimeText = $vm->uptimeDisplay ?: '—';
        $ramTone = $vm->ramPct === null ? 'muted' : match (true) {
            (int) $vm->ramPct >= 90 => 'danger',
            (int) $vm->ramPct >= 75 => 'warning',
            default => 'success',
        };
        $storageTone = $vm->storagePct === null ? 'muted' : match (true) {
            (int) $vm->storagePct >= 90 => 'danger',
            (int) $vm->storagePct >= 75 => 'warning',
            default => 'success',
        };
    @endphp

    <style>
        {{-- Operations Console shell. Values are design tokens only, so the
             same layout holds in light and dark ([data-bs-theme="dark"]). --}}
        .srv-console { font-family: var(--font-sans); color: var(--color-text); }
        .srv-hero { padding: var(--space-3) var(--space-4); border: 1px solid var(--color-border); border-radius: var(--radius-lg); background: var(--color-surface); }
        .srv-hero__mark { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; flex-shrink: 0; border-radius: var(--radius-md); background: var(--color-primary-subtle); color: var(--color-primary); font-size: var(--text-lg); }
        .srv-hero__title { margin: 0; font-size: var(--text-xl); font-weight: var(--font-weight-semibold); line-height: var(--leading-tight); letter-spacing: var(--tracking-tight); color: var(--color-text); }
        .srv-hero__meta { display: flex; flex-wrap: wrap; gap: var(--space-1) var(--space-3); font-size: var(--text-xs); color: var(--color-text-muted); }
        .srv-hero__meta code { font-family: var(--font-mono); font-size: var(--text-xs); color: var(--color-text); }
        .srv-badge { font-size: var(--text-xs); font-weight: var(--font-weight-medium); }
        #retestBtn { white-space: nowrap; }

        .srv-strip { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); margin-top: var(--space-3); padding: var(--space-2) var(--space-3); border: 1px solid color-mix(in srgb, var(--color-warning) 35%, var(--color-border)); border-radius: var(--radius-md); background: var(--color-warning-subtle); color: var(--color-text); font-size: var(--text-sm); }
        .srv-strip--error { border-color: color-mix(in srgb, var(--color-danger) 35%, var(--color-border)); background: var(--color-danger-subtle); }
        .srv-strip__text { flex: 1 1 24ch; min-width: 0; line-height: var(--leading-normal); }
        .srv-strip__action { display: inline-flex; align-items: center; width: auto !important; padding: var(--space-1) var(--space-2); border: 1px solid var(--color-border); border-radius: var(--radius-sm); background: transparent; color: var(--color-text); font-family: var(--font-sans); font-size: var(--text-xs); font-weight: var(--font-weight-medium); line-height: var(--leading-normal); text-decoration: none; white-space: nowrap !important; }
        .srv-strip__action:hover { background: var(--color-bg-subtle); color: var(--color-text); text-decoration: none; }
        .srv-strip__action:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: 1px; }

        .srv-tile { height: 100%; padding: var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); }
        .srv-tile__label { display: block; color: var(--color-text-muted); font-size: var(--text-xs); font-weight: var(--font-weight-medium); letter-spacing: var(--tracking-wide); text-transform: uppercase; }
        .srv-tile__value { display: block; margin-top: var(--space-1); color: var(--color-text); font-size: var(--text-2xl); font-weight: var(--font-weight-semibold); line-height: var(--leading-tight); letter-spacing: var(--tracking-tight); font-variant-numeric: tabular-nums; }
        .srv-tile__unit { color: var(--color-text-muted); font-size: var(--text-sm); font-weight: var(--font-weight-regular); letter-spacing: var(--tracking-normal); }
        .srv-tile__sub { display: block; margin-top: var(--space-1); color: var(--color-text-muted); font-size: var(--text-xs); line-height: var(--leading-normal); }
        .srv-tile__track { height: var(--space-1); margin-top: var(--space-2); border-radius: var(--radius-full); background: var(--color-bg-muted); overflow: hidden; }
        .srv-tile__bar { height: 100%; border-radius: var(--radius-full); background: var(--color-success); }
        .srv-tile__bar[data-tone="warning"] { background: var(--color-warning); }
        .srv-tile__bar[data-tone="danger"] { background: var(--color-danger); }
        .srv-tile__bar[data-tone="muted"] { background: var(--color-border-strong); }

        .srv-tabs .nav-tabs { flex-wrap: wrap; gap: var(--space-1); border-bottom: 1px solid var(--color-border); }
        .srv-tabs .nav-link { border: 0; border-bottom: 2px solid transparent; border-radius: var(--radius-sm) var(--radius-sm) 0 0; background: transparent; color: var(--color-text-muted); font-size: var(--text-sm); font-weight: var(--font-weight-medium); padding: var(--space-2) var(--space-3); }
        .srv-tabs .nav-link:hover { color: var(--color-text); background: var(--color-bg-subtle); }
        .srv-tabs .nav-link.active { color: var(--color-primary); border-bottom-color: var(--color-primary); background: transparent; }
        .srv-tabs .nav-link:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: -2px; }
        .srv-tabs .tab-content > .tab-pane { padding-top: var(--space-3); }

        @media (prefers-reduced-motion: reduce) { .srv-console * { transition: none !important; animation: none !important; } }
    </style>

    <div class="srv-console">
        {{-- Compact identity row --}}
        <div class="srv-hero">
            <div class="d-flex flex-wrap align-items-center gap-3">
                <span class="srv-hero__mark" aria-hidden="true"><i class="bi bi-server"></i></span>
                <div class="flex-grow-1">
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <h1 class="srv-hero__title">{{ $server->name }}</h1>
                        <x-adminlte.partials.status-badge :status="$server->status" />
                        <span class="badge text-bg-info rounded-pill srv-badge">{{ $displayType }}</span>
                        <span class="badge rounded-pill text-bg-{{ $connBadgeTheme }} srv-badge" id="connectionStatusBadge">
                            <span class="d-inline-block rounded-circle me-1 align-middle {{ $connDot }}" style="width:8px;height:8px;"></span>
                            {{ ucfirst($connStatus) }}
                        </span>
                    </div>
                    {{-- Panel host is the plain-string panel/SSH host, distinct from the IP leases card below.
                         API URL / username live in the Hosting tab — kept out of the hero to avoid duplication. --}}
                    <div class="srv-hero__meta mt-1">
                        <span><i class="bi bi-hdd-network me-1" aria-hidden="true"></i>Host: <code>{{ $server->ip_address }}</code></span>
                        <span><i class="bi bi-collection me-1" aria-hidden="true"></i>Group:
                            @forelse ($groups as $member)
                                <span class="fw-semibold">{{ $member->group?->name ?? 'Deleted group' }}</span>@if (! $loop->last), @endif
                            @empty
                                <span class="text-muted">None</span>
                            @endforelse
                        </span>
                        <span><i class="bi bi-clock me-1" aria-hidden="true"></i><span id="lastCheckedAt">{{ $server->last_checked_at ? 'Last checked '.$server->last_checked_at->diffForHumans() : 'Never checked' }}</span></span>
                        @if ($connStatus === 'connected' && $vm->hostname)
                            <span><i class="bi bi-info-circle me-1" aria-hidden="true"></i>{{ $vm->hostname }}</span>
                        @endif
                    </div>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="{{ route('admin.servers.connect', $server) }}" class="btn btn-sm btn-outline-primary" aria-label="Connect">
                        <i class="bi bi-plug me-1"></i> Connect
                    </a>
                    @can('hosting.manage')
                        <a href="{{ route('admin.servers.edit', $server) }}" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-pencil me-1"></i> Edit
                        </a>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="retestBtn">
                            <span class="btn-label"><i class="bi bi-arrow-clockwise me-1"></i> Re-test Connection</span>
                            <span class="spinner-border spinner-border-sm d-none" role="status" aria-hidden="true"></span>
                        </button>
                    @endcan
                </div>
            </div>
            <div id="retestAlert" class="d-none mt-3">
                <div class="alert mb-0" id="retestAlertBox"></div>
            </div>
        </div>

        {{-- Stale / failed telemetry strip --}}
        @if ($showStaleStrip)
            <div class="srv-strip {{ $connStatus === 'failed' ? 'srv-strip--error' : '' }}" role="status">
                <i class="bi {{ $connStatus === 'failed' ? 'bi-exclamation-octagon' : 'bi-clock-history' }}" aria-hidden="true"></i>
                <div class="srv-strip__text">
                    @if ($connStatus === 'failed' && $server->connection_error)
                        <span id="connectionErrorAlert"><strong>Connection failed.</strong> {{ $server->connection_error }}</span>
                    @elseif (! $server->last_checked_at)
                        <span>Live data may be stale — never checked.</span>
                    @else
                        <span>Live data may be stale — last checked {{ $server->last_checked_at->diffForHumans() }}.</span>
                    @endif
                </div>
                @can('hosting.manage')
                    <button type="button" class="srv-strip__action" data-retest-now>
                        <i class="bi bi-arrow-clockwise me-1"></i> Re-test now
                    </button>
                @endcan
            </div>
        @endif

        {{-- Live capacity at a glance; the compact panels below hold the detail. --}}
        <div class="row g-2 g-xl-3 mt-1">
            <div class="col-6 col-xl-3"><div class="srv-tile" data-available="live-ram">
                <span class="srv-tile__label">Memory</span>
                <span class="srv-tile__value">{{ $ramUsedText }} of {{ $ramTotalText }}</span>
                <span class="srv-tile__sub">Used of total · {{ $ramPctText }}</span>
                <div class="srv-tile__track" aria-hidden="true"><div class="srv-tile__bar" data-tone="{{ $ramTone }}" style="width: {{ (int) ($vm->ramPct ?? 0) }}%"></div></div>
            </div></div>
            <div class="col-6 col-xl-3"><div class="srv-tile" data-available="live-storage">
                <span class="srv-tile__label">Storage</span>
                <span class="srv-tile__value">{{ $storageUsedText }} of {{ $storageTotalText }}</span>
                <span class="srv-tile__sub">Used of total · {{ $storagePctText }}</span>
                <div class="srv-tile__track" aria-hidden="true"><div class="srv-tile__bar" data-tone="{{ $storageTone }}" style="width: {{ (int) ($vm->storagePct ?? 0) }}%"></div></div>
            </div></div>
            <div class="col-6 col-xl-3"><div class="srv-tile">
                <span class="srv-tile__label">Compute</span>
                <span class="srv-tile__value">{{ $cpuText }}</span>
                <span class="srv-tile__sub">@if ($isProxmox)@if ($proxmoxNodeCount !== null){{ $proxmoxNodeCount }} nodes · @endif avg load {{ $loadText }}@else Average load · {{ $loadText }}@endif</span>
            </div></div>
            <div class="col-6 col-xl-3"><div class="srv-tile">
                <span class="srv-tile__label">Uptime</span>
                <span class="srv-tile__value">{{ $uptimeText }}</span>
                <span class="srv-tile__sub">@if ($vm->bootTime) @if ($isProxmox) Cluster up (longest node) · Oldest boot {{ $vm->bootTime }} @else Booted {{ $vm->bootTime }} @endif @else Since last boot @endif</span>
            </div></div>
        </div>

        {{-- Tabbed console --}}
        <div class="row g-xl-3 mt-3">
            <div class="col-12">
                <div class="srv-tabs">
                    <ul class="nav nav-tabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="srv-overview-tab" data-bs-toggle="tab" data-bs-target="#srv-overview" type="button" role="tab" aria-controls="srv-overview" aria-selected="true">Overview</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="srv-vms-tab" data-bs-toggle="tab" data-bs-target="#srv-vms" type="button" role="tab" aria-controls="srv-vms" aria-selected="false">Virtual machines</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="srv-hosting-tab" data-bs-toggle="tab" data-bs-target="#srv-hosting" type="button" role="tab" aria-controls="srv-hosting" aria-selected="false">Hosting</button>
                        </li>
                    </ul>
                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="srv-overview" role="tabpanel" aria-labelledby="srv-overview-tab">
                            {{-- Essential Information --}}
                            <x-adminlte-card class="mb-3">
                                @if (! $isConnected)
                                    <div class="text-center py-4">
                                        <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-body-secondary mb-3" style="width:48px;height:48px;">
                                            <i class="bi bi-wifi-off text-muted" style="font-size:1.25rem;"></i>
                                        </div>
                                        <p class="text-muted small mb-2">
                                            @if ($connStatus === 'failed')
                                                Connection failed — fix the credentials and re-test to load live data.
                                            @elseif ($connStatus === 'untested')
                                                No live data yet — test the connection to load version, capacity and VM counts.
                                            @else
                                                Not connected.
                                            @endif
                                        </p>
                                        {{-- connection_error is shown in the strip above — not repeated here --}}
                                        <p class="small text-muted mb-0">Use <strong>Re-test Connection</strong> above to refresh. Saving is allowed even when the test fails.</p>
                                    </div>
                                @else
                                    @include('admin.servers.partials._essential-panels', ['server' => $server, 'vm' => ($vm ?? null), 'freshError' => ($freshError ?? null), 'overviewCompact' => true])

                                    @if ($isProxmox)
                                        @include('admin.servers.partials._essential-proxmox', ['server' => $server, 'vm' => ($vm ?? null), 'liveVms' => ($liveVms ?? null)])
                                    @endif
                                @endif
                            </x-adminlte-card>

                            @if(($server->server_type ?? $server->panel_type) === 'hyperv')
                                @include('admin.servers.partials._winrm-guide', ['serverType' => 'hyperv', 'server' => $server, 'typeSlug' => 'hyperv'])
                            @endif
                        </div>

                        <div class="tab-pane fade" id="srv-vms" role="tabpanel" aria-labelledby="srv-vms-tab">
                            @if($isVirtualization)
                                {{-- Virtualization: one merged provisioned + live inventory table (see _vm-list partial). --}}
                                @php
                                    $vmInvHeader = (isset($vmInventory) && is_array($vmInventory)) ? $vmInventory : null;
                                    $vmInvHeaderRows = (is_array($vmInvHeader['rows'] ?? null)) ? $vmInvHeader['rows'] : null;
                                    $vmBuiltCount = $vmInvHeaderRows !== null
                                        ? count($vmInvHeaderRows)
                                        : ($panelAccountsTotal ?? ($panelAccounts ?? collect())->count());
                                    $vmLiveTotal = ! (bool)($vmInvHeader['liveUnavailable'] ?? true) ? ($vmInvHeader['liveTotal'] ?? null) : null;
                                    $vmMissingUnexpected = (int)($vmInvHeader['missingUnexpectedCount'] ?? 0);
                                @endphp
                                <x-adminlte-card icon="bi bi-cpu" title="Virtual Machines — built on {{ $server->name }}">
                                    <div class="d-flex align-items-center flex-wrap gap-2 mb-3">
                                        @if($vmLiveTotal !== null)
                                            <span class="badge text-bg-secondary">{{ $vmLiveTotal }} on host</span>
                                        @endif
                                        <span class="badge text-bg-secondary">{{ $vmBuiltCount }} built</span>
                                        @if($vmMissingUnexpected > 0)
                                            <span class="badge text-bg-warning"><i class="bi bi-exclamation-triangle me-1"></i>{{ $vmMissingUnexpected }} missing on host</span>
                                        @endif
                                        <span class="text-muted small">Each VM is provisioned from an order and runs on this host.</span>
                                    </div>
                                    @include('admin.servers.partials._vm-list', ['server' => $server, 'vm' => ($vm ?? null), 'vmInventory' => ($vmInventory ?? null), 'panelAccounts' => ($panelAccounts ?? collect())])
                                </x-adminlte-card>
                            @else
                                <x-adminlte.partials.empty-state icon="bi bi-cpu" title="This server has no virtualization inventory." size="sm" />
                            @endif
                        </div>

                        <div class="tab-pane fade" id="srv-hosting" role="tabpanel" aria-labelledby="srv-hosting-tab">
                            {{-- Accounts on this server — hidden on virtualization servers with zero hosting rows (VMs card covers them) --}}
                            @if(!$isVirtualization || ($hostingAccounts ?? $server->hostingAccounts)->count() > 0)
                                <x-adminlte-card icon="bi bi-hdd-stack" title="Hosting Accounts">
                                    @php
                                        $hostingSource = $hostingAccounts ?? $server->hostingAccounts;
                                        $hostingList = $hostingSource instanceof \Illuminate\Contracts\Pagination\Paginator ? collect($hostingSource->items()) : $hostingSource;
                                    @endphp
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Username</th><th>Customer</th><th>Package</th><th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse ($hostingList as $account)
                                                    <tr>
                                                        <td>
                                                            <a href="{{ route('admin.hosting.show', $account) }}"><strong>{{ $account->username ?: $account->host_name }}</strong></a>
                                                            @if ($account->domain)
                                                                <div class="text-muted small">{{ $account->domain }}</div>
                                                            @endif
                                                        </td>
                                                        <td class="text-muted">{{ $account->customer?->full_name ?? '—' }}</td>
                                                        <td class="text-muted">{{ $account->product?->name ?? '—' }}</td>
                                                        <td><x-adminlte.partials.status-badge :status="$account->status" /></td>
                                                    </tr>
                                                @empty
                                                    <x-ui.empty-table-row :col-span="4" icon="bi bi-hdd-stack" title="No accounts on this server." />
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @if(isset($hostingAccounts) && $hostingAccounts instanceof \Illuminate\Contracts\Pagination\Paginator)
                                        <div class="mt-3">{{ $hostingAccounts->appends(request()->query())->links() }}</div>
                                    @endif
                                </x-adminlte-card>
                            @endif

                            {{-- Single source for connection config. Name / IP / Type / Status / Connection / Last-checked
                                 live in the hero above; Port / SSL / Verify TLS live in the transport strip (Hyper-V). --}}
                            <x-adminlte-card icon="bi bi-info-circle" title="Details">
                                <table class="table table-sm table-borderless mb-0">
                                    <tbody>
                                        <tr><th class="text-muted w-25">API URL</th><td class="text-break">{{ $server->api_url ?? '—' }}</td></tr>
                                        <tr><th class="text-muted">API username</th><td>{{ $server->api_username ?? '—' }}</td></tr>
                                        <tr><th class="text-muted">Max accounts</th><td>{{ $server->max_accounts > 0 ? $server->max_accounts : 'Unlimited' }}</td></tr>
                                        <tr><th class="text-muted">Service instances</th><td>{{ $serviceInstancesTotal }}</td></tr>
                                        <tr><th class="text-muted">Server Group</th><td>
                                            @forelse ($groups as $member)
                                                <span class="badge text-bg-info me-1">{{ $member->group?->name ?? 'Deleted group' }}</span>
                                            @empty
                                                <span class="text-muted">— Not assigned</span>
                                            @endforelse
                                        </td></tr>
                                    </tbody>
                                </table>
                            </x-adminlte-card>

                            @can('hosting.manage')
                                {{-- Danger zone: deleting a misconfigured server. Refused while the
                                     server is still referenced, so this is safe to expose here. --}}
                                <div>
                                    <h2 class="h6 mb-2">Danger zone</h2>
                                    <button type="button" class="btn btn-sm btn-outline-danger"
                                            data-bs-toggle="modal" data-bs-target="#delete-server-{{ $server->id }}">
                                        <i class="bi bi-trash me-1" aria-hidden="true"></i> Delete server
                                    </button>
                                    <p class="text-muted small mt-2 mb-0">Deleting removes the server record and its group memberships. It is refused while hosting accounts, services, panel accounts or resource pools still reference this server — move or terminate those first.</p>
                                </div>
                            @endcan
                        </div>
                    </div>
                </div>
            </div>
        </div>

        @can('hosting.manage')
            <x-adminlte.partials.confirm-modal
                :id="'delete-server-' . $server->id"
                title="Delete server"
                :message="'Delete ' . $server->name . '? This removes the server record and its group memberships.'"
                :action="route('admin.servers.destroy', $server)"
            />
        @endcan
    </div>

@push('js')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('retestBtn');
    const badge = document.getElementById('connectionStatusBadge');
    const lastChecked = document.getElementById('lastCheckedAt');
    const alertWrap = document.getElementById('retestAlert');
    const alertBox = document.getElementById('retestAlertBox');
    const errorAlert = document.getElementById('connectionErrorAlert');
    if (!btn) return;
    // The strip shares one re-test workflow with the hero button.
    document.querySelectorAll('[data-retest-now]').forEach(function (trigger) {
        trigger.addEventListener('click', function () { btn.click(); });
    });
    const url = @json(route('admin.servers.test-connection', $server));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());

    btn.addEventListener('click', async function () {
        const spinner = btn.querySelector('.spinner-border');
        const label = btn.querySelector('.btn-label');
        btn.disabled = true;
        if (spinner) spinner.classList.remove('d-none');
        if (label) label.classList.add('opacity-50');
        if (alertWrap) alertWrap.classList.add('d-none');
        const skeleton = document.querySelector('.retest-skeleton');
        if (skeleton) skeleton.classList.remove('d-none');

        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                body: JSON.stringify({}),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                if (alertWrap && alertBox) {
                    alertWrap.classList.remove('d-none');
                    alertBox.className = 'alert alert-danger mb-0';
                    alertBox.textContent = data.message || data.error || 'Re-test failed (' + res.status + ').';
                }
                return;
            }
            const ok = !!data.ok;
            const message = data.message || data.error || (ok ? 'Connected.' : 'Failed.');
            const latency = data.latencyMs ?? data.latency_ms ?? data.latency;
            if (alertWrap && alertBox) {
                alertWrap.classList.remove('d-none');
                alertBox.className = 'alert mb-0 ' + (ok ? 'alert-success' : 'alert-danger');
                // message carries host-derived text — render as text, never HTML.
                alertBox.textContent = '';
                const icon = document.createElement('i');
                icon.className = 'bi ' + (ok ? 'bi-check-circle' : 'bi-exclamation-triangle') + ' me-1';
                alertBox.appendChild(icon);
                alertBox.appendChild(document.createTextNode(message + (latency ? ' · ' + latency + ' ms' : '')));
            }
            if (badge) {
                const theme = ok ? 'success' : 'danger';
                const dot = ok ? 'bg-success' : 'bg-danger';
                badge.className = 'badge rounded-pill text-bg-' + theme;
                badge.innerHTML = '<span class="d-inline-block rounded-circle me-1 align-middle ' + dot + '" style="width:8px;height:8px;"></span>' + (ok ? 'Connected' : 'Failed');
            }
            if (lastChecked) {
                lastChecked.textContent = 'Last checked just now' + (latency ? ' · ' + latency + ' ms' : '');
            }
            if (ok && errorAlert) { errorAlert.remove(); }
            if (!ok && data.error && !errorAlert) {
                // append error under header
            }
            if (window.toastr) {
                if (ok) toastr.success(message);
                else toastr.error(message);
            }
            // Reload after short delay to refresh Essential Information metrics without manual reload
            setTimeout(() => window.location.reload(), 1200);
        } catch (e) {
            if (alertWrap && alertBox) {
                alertWrap.classList.remove('d-none');
                alertBox.className = 'alert alert-danger mb-0';
                alertBox.textContent = (e && e.message) ? e.message : 'Network error during re-test.';
            }
        } finally {
            btn.disabled = false;
            if (spinner) spinner.classList.add('d-none');
            if (label) label.classList.remove('opacity-50');
            const sk = document.querySelector('.retest-skeleton');
            if (sk) sk.classList.add('d-none');
        }
    });
});
</script>
<script>
// VMId copy buttons in the merged VM table — same .copy-btn[data-copy] pattern
// as admin/system/index, but a single delegated listener (rows render via partial).
document.addEventListener('click', function (event) {
    var btn = event.target && event.target.closest ? event.target.closest('.copy-btn[data-copy]') : null;
    if (!btn) return;
    var text = btn.getAttribute('data-copy') || '';
    if (!text) return;
    var original = btn.innerHTML;
    var done = function () {
        btn.innerHTML = '<i class="bi bi-check-lg"></i>';
        setTimeout(function () { btn.innerHTML = original; }, 1200);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, done);
    } else {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.cssText = 'position:fixed;opacity:0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (err) {}
        document.body.removeChild(ta);
        done();
    }
});
</script>
<script>
// Unrecorded-VM destroy: enable the submit only when the typed value matches
// the VMID. UX only — the server re-validates the confirmation, ownership and
// template status before anything is deleted.
document.addEventListener('input', function (event) {
    var input = event.target && event.target.closest ? event.target.closest('[data-vm-destroy-form] input[name="confirm"]') : null;
    if (!input) return;
    var form = input.closest('[data-vm-destroy-form]');
    var expected = form ? (form.getAttribute('data-confirm-expected') || '') : '';
    var submit = form ? form.querySelector('button[type="submit"]') : null;
    if (submit) submit.disabled = input.value.trim() !== expected;
});
</script>
@endpush
@stop
