{{-- Essential 4-card grid (todo 8 canonical): Host / Uptime / Available / Consumption.
    Vars: $server, $vm (ServerDetailViewModel|null), plus view-scope
    $poolAvailability (todo 10 entitlement rows), $consumptionRows (todo 10
    metered + legacy rows), $provisionedTotal / $schedulerLoad (todo 11).
    Dumb — all parsing in ViewModel / controller aggregates. Frozen vocabulary
    (todo 1): missing scalar renders —, missing census source renders
    "No remote data", disconnected renders "No data yet — Re-test".
    SOURCE→CARD TABLE:
      Host: hostname + version + latency + single Transport strip (Hyper-V only:
        host:port + one security badge — "No SSL" already implies TLS is moot).
      Uptime: Hyper-V uptimeDisplay + bootTime, else SNMP snmpUptime (labeled), else frozen empty.
      Available: Live telemetry (Hyper-V RAM/storage bars, CPU load, SNMP gauges
        tagged once) + Entitlement pools ($poolAvailability) + Census (todo 11
        labels + drift badge) as separately labeled sections.
      Consumption: metered usage_records rows + legacy quota rows, separately labeled.
    No fact appears twice anywhere in this section: the page header owns the IP
    address and the API URL, RAM/storage print used-of-total + share only (free
    and the aggregate are derivable), a volume row is shown only when there is
    more than one real volume, the Hyper-V run/stop split replaces the census
    total it is made of, and labeled groups with nothing to say are hidden
    (zero-value usage rows and all-zero quota rows never render). --}}
@php
    $vm = $vm ?? null;
    $hostname = $vm?->hostname ?? ($hostname ?? $server->ip_address ?? null);
    $version = $vm?->version ?? ($version ?? '');
    $latency = $vm?->latency ?? ($latency ?? null);
    $isHyperv = $vm?->isHyperv ?? (($server->server_type ?? null) === 'hyperv');
    $isProxmox = (($server->server_type ?? $server->panel_type ?? null) === 'proxmox');
    // Census (todo 11): explicit meanings, never silent substitution.
    // Remote = connection_meta.totalAccounts (Hyper-V: meta.meta.vmCounts.total);
    // missing remote renders —, Plesk stub renders "No remote data" (never "0 servers").
    $remoteTotal = $vm?->remoteTotal;
    $localTotal = $vm?->localTotal;
    $hasDrift = $vm?->hasDrift ?? false;
    // Hyper-V with a failed live fetch has no census source: never print a
    // number we do not have (missing scalar renders —, missing census source
    // renders No remote data). Non-Hyper-V behaviour unchanged.
    $hypervNoRemote = $isHyperv && ! ($vm?->hasVmCounts ?? false) && $remoteTotal === null;
    $censusCheckedAt = $vm?->censusCheckedAt;
    $provisionedTotal = $provisionedTotal ?? null;
    $schedulerLoad = $schedulerLoad ?? null;
    $capDisplay = ($server->max_accounts ?? 0) > 0 ? $server->max_accounts : 'Unlimited';
    // Uptime sources: Hyper-V meta wins, SNMP bridge (todo 9) labeled fallback.
    $uptimeDisplay = $vm?->uptimeDisplay;
    $bootTime = $vm?->bootTime;
    $snmpUptime = $vm?->snmpUptime;
    // Available: live telemetry (Hyper-V bars + SNMP gauges, todo 9).
    $ramTotal = $vm?->ramTotal;
    $ramUsed = $vm?->ramUsed;
    $ramPct = $vm?->ramPct;
    $storageTotal = $vm?->storageTotal;
    $storageFree = $vm?->storageFree;
    $storageUsed = $vm?->storageUsed;
    $storagePct = $vm?->storagePct;
    $volumes = $vm?->volumes;
    $logicalCpu = $vm?->logicalCpu;
    $cpuLoadPercent = $vm?->cpuLoadPercent;
    $snmpCpu = $vm?->snmpCpu;
    $snmpMem = $vm?->snmpMem;
    $snmpDisks = $vm?->snmpDisks;
    $snmpSource = $vm?->snmpSource;
    $snmpCollectedAt = $vm?->snmpCollectedAt;
    $vmCounts = $vm?->vmCounts ?? ($vmCounts ?? null);
    $isStale = $vm?->isStale ?? false;
    $hasVmCounts = $vm?->hasVmCounts ?? false;
    // Census remote cell: the run/stop split IS the remote total, so it replaces
    // it rather than printing the same VMs twice. Built here (not with inline
    // directives) so no @if can be glued to a word and leak as literal text.
    // Proxmox with nothing visible has no census source either: a blind
    // credential must read "No remote data", never a false 0.
    $proxmoxNoRemote = $isProxmox && ! $hasVmCounts && $remoteTotal === null;
    $remoteDisplay = '—';
    if ($hasVmCounts && is_array($vmCounts)) {
        $remoteDisplay = ((int) ($vmCounts['running'] ?? 0)).' running · '.((int) ($vmCounts['stopped'] ?? 0)).' stopped';
        if ((int) ($vmCounts['saved'] ?? 0) > 0) {
            $remoteDisplay .= ' · '.((int) $vmCounts['saved']).' saved';
        }
    } elseif ($remoteTotal !== null) {
        $remoteDisplay = (string) $remoteTotal;
    } elseif ($hypervNoRemote || $proxmoxNoRemote || ($server->server_type ?? null) === 'plesk') {
        $remoteDisplay = 'No remote data';
    }
    // Proxmox transport: auth badge source (cold loads read the flat
    // persisted meta, fresh renders the nested DTO meta — either wins).
    $hvMetaForTransport = is_array($vm?->hv ?? null) ? $vm->hv : [];
    $topMetaForTransport = is_array($vm?->meta ?? null) ? $vm->meta : [];
    $proxmoxAuthRaw = $hvMetaForTransport['auth_type'] ?? $topMetaForTransport['auth_type'] ?? null;
    $proxmoxAuth = is_string($proxmoxAuthRaw) && strtolower(trim($proxmoxAuthRaw)) === 'ticket' ? 'Ticket' : 'Token';
    $proxmoxNodeCountRaw = $hvMetaForTransport['node_count'] ?? $topMetaForTransport['node_count'] ?? null;
    $proxmoxNodeCount = is_numeric($proxmoxNodeCountRaw) ? (int) $proxmoxNodeCountRaw : null;
    $freshError = $freshError ?? null;
    // Aggregates (todo 10): pools-minus-allocations + usage/quotas, read-only rows.
    $poolAvailability = $poolAvailability ?? [];
    $consumptionRows = $consumptionRows ?? [];
    // Zero-value rows are dropped once, here: a 0 B quota is a missing setting,
    // never usage, and an all-zero block must not render at all.
    $isNonZeroRow = fn ($r) => is_numeric($r['value'] ?? null) && (float) $r['value'] != 0.0;
    $meteredRows = array_values(array_filter(is_array($consumptionRows) ? $consumptionRows : [], fn ($r) => ($r['source'] ?? '') === 'metered' && $isNonZeroRow($r)));
    $legacyRows = array_values(array_filter(is_array($consumptionRows) ? $consumptionRows : [], fn ($r) => ($r['source'] ?? '') === 'legacy' && $isNonZeroRow($r)));
    $hasLive = $ramTotal !== null || $storageFree !== null || (is_numeric($storageTotal) && $storageTotal > 0)
        || $logicalCpu !== null || $cpuLoadPercent !== null
        || $snmpCpu !== null || $snmpMem !== null || $snmpDisks !== null;
    $overviewCompact = (bool) ($overviewCompact ?? false);
    $panelColClass = $overviewCompact ? 'col-12 col-md-6' : 'col-6 col-lg-3';
    $panelUptimeDisplay = $overviewCompact ? null : ($uptimeDisplay ?? null);
    $panelBootTime = $overviewCompact ? null : ($bootTime ?? null);
    // Per-volume rows only when they carry a fact the aggregate does
    // not: more than one real volume. Zero-size drives are device
    // artefacts (empty CD/removable), never capacity.
    $realVolumes = array_values(array_filter(is_array($volumes) ? $volumes : [], fn ($v) => is_array($v) && is_numeric($v['total'] ?? $v['Total'] ?? null) && (int) ($v['total'] ?? $v['Total']) > 0));
    // Compact-only projections. The four-card branch never reads these.
    $compactVolume = null;
    foreach ($realVolumes as $rv) {
        if (strcasecmp(trim((string) ($rv['name'] ?? $rv['Name'] ?? '')), 'C') === 0) {
            $compactVolume = $rv;
            break;
        }
    }
    if ($compactVolume === null && $realVolumes !== []) {
        $compactVolume = $realVolumes[0];
    }
    $compactSwitches = is_array($vm?->switchList ?? null) ? $vm->switchList : [];
    $compactMeta = is_array($vm?->meta ?? null) ? $vm->meta : [];
    $compactHvMeta = is_array($vm?->hv ?? null) ? $vm->hv : [];
    $compactTemplates = [];
    $compactPxTemplates = is_array($compactMeta['proxmox_templates'] ?? null) ? $compactMeta['proxmox_templates'] : (is_array($compactHvMeta['proxmox_templates'] ?? null) ? $compactHvMeta['proxmox_templates'] : []);
    $compactPxDefault = $compactMeta['proxmox_template_default'] ?? $compactHvMeta['proxmox_template_default'] ?? null;
    foreach ($compactPxTemplates as $pt) {
        $ptArr = is_array($pt) ? $pt : [];
        $ptId = trim((string) ($ptArr['vmid'] ?? ''));
        if ($ptId === '') {
            continue;
        }
        $ptLabel = trim((string) ($ptArr['label'] ?? ''));
        $compactTemplates[] = [
            'label' => $ptLabel !== '' ? $ptLabel : $ptId,
            'default' => $compactPxDefault !== null && (string) $compactPxDefault === $ptId,
        ];
    }
    if (method_exists($server, 'hypervTemplateVms')) {
        $compactHvDefault = $server->hypervDefaultTemplate();
        $compactHvOptions = method_exists($server, 'hypervTemplateOptions') ? $server->hypervTemplateOptions() : [];
        foreach ($server->hypervTemplateVms() as $ht) {
            $htName = trim((string) $ht);
            if ($htName === '') {
                continue;
            }
            $htLabel = $htName;
            if (is_array($compactHvOptions)) {
                foreach ($compactHvOptions as $opt) {
                    if ((string) ($opt['name'] ?? '') === $htName) {
                        $htLabel = (string) ($opt['label'] ?? $htName);
                        break;
                    }
                }
            }
            $compactTemplates[] = [
                'label' => $htLabel,
                'default' => $compactHvDefault !== null && (string) $compactHvDefault === $htName,
            ];
        }
    }
@endphp
<div class="row g-3" id="essentialPanels">
@if ($overviewCompact)
    @php
        $compactDevice = $server->device ?? null;
        $compactIps = $server->ipAddresses ?? collect();
    @endphp
    {{-- One panel: two columns for connection/census, device + IP leases below.
         The show-page card supplies the visible title; keep the name for a11y. --}}
    <div class="col-12">
        <div class="border rounded-3 h-100" style="border-color:var(--color-border); border-radius:var(--radius-lg); background:var(--color-surface);">
            <h2 class="visually-hidden" style="font-size:var(--text-sm);">Essential Information</h2>
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2" style="padding:var(--space-2) var(--space-3); border-bottom:1px solid var(--color-border);">
                <span class="text-muted" style="font-size:var(--text-xs); text-transform:uppercase;">
                    @if ($server->last_checked_at)Last checked {{ $server->last_checked_at }}@else Never checked @endif
                </span>
                @if ($isStale)
                    <button type="button" class="btn btn-sm btn-outline-warning py-0" data-retest-proxy="retestBtn" style="font-size:var(--text-xs);">Re-test</button>
                @endif
            </div>
            <div class="row g-3" style="padding:var(--space-3);">
                {{-- LEFT — Host & connection. --}}
                <div class="col-12 col-md-6" data-card="host">
                    <div class="fw-semibold mb-2" style="font-size:var(--text-sm);">Host &amp; connection</div>
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                        <span class="text-muted">Hostname</span>
                        <span class="fw-semibold text-truncate">{{ $hostname ?: $server->ip_address }}</span>
                    </div>
                    @if (! empty($vm?->hostOS))
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">Operating system</span>
                            <span class="fw-semibold text-end">{{ $vm->hostOS }}</span>
                        </div>
                    @endif
                    @if (! empty($vm?->osBuild))
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">Build</span>
                            <span class="fw-semibold text-end">{{ $vm->osBuild }}</span>
                        </div>
                    @endif
                    @if (! empty($vm?->hypervVersion))
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">Hyper-V version</span>
                            <span class="fw-semibold text-end">{{ $vm->hypervVersion }}</span>
                        </div>
                    @endif
                    @if ($isHyperv || $isProxmox)
                        <div class="d-flex flex-wrap align-items-center gap-1 mt-2 pt-2" style="border-top:1px solid var(--color-border); font-size:var(--text-xs);" data-transport="strip">
                            <span class="text-muted" style="text-transform:uppercase;">Transport</span>
                            <code>{{ $vm?->transportHost }}:{{ $vm?->transportPort }}</code>
                            @if ($vm?->metaUseSsl !== null)
                                @if ($vm?->metaUseSsl)
                                    <span class="badge text-bg-success" style="font-size:var(--text-xs);">SSL</span>
                                    @if ($vm?->metaVerifyTls === false)
                                        <span class="badge text-bg-warning" style="font-size:var(--text-xs);">Verify TLS off</span>
                                    @endif
                                @else
                                    <span class="badge text-bg-secondary" style="font-size:var(--text-xs);">No SSL</span>
                                @endif
                            @endif
                            @if ($isProxmox)
                                <span class="badge text-bg-info" style="font-size:var(--text-xs);">{{ $proxmoxAuth }}</span>
                                @if (($vm?->metaVerifyTls ?? null) === false && $vm?->metaUseSsl === null)
                                    <span class="badge text-bg-warning" style="font-size:var(--text-xs);">Verify TLS off</span>
                                @endif
                            @endif
                        </div>
                    @endif
                    @if ($vm?->latency !== null)
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">Last poll latency</span>
                            <span class="fw-semibold">{{ $vm->latency }} ms</span>
                        </div>
                    @endif
                    @if ($compactVolume !== null)
                        @php
                            $cvTotal = (int) ($compactVolume['total'] ?? $compactVolume['Total'] ?? 0);
                            $cvUsed = (int) ($compactVolume['used'] ?? $compactVolume['Used'] ?? 0);
                            $cvName = trim((string) ($compactVolume['name'] ?? $compactVolume['Name'] ?? 'C'));
                            $cvPct = $cvTotal > 0 ? min(100, round($cvUsed / $cvTotal * 100)) : null;
                        @endphp
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">Volume {{ $cvName }}:</span>
                            <span class="fw-semibold text-end">{{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($cvUsed) }} of {{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($cvTotal) }}@if ($cvPct !== null)<span class="fw-normal text-muted"> · {{ $cvPct }}%</span>@endif</span>
                        </div>
                    @endif
                    {{-- Top cards own uptime; keep only the test hook and frozen empty-state sentence. --}}
                    <div class="d-none" data-card="uptime">
                        @if ($isProxmox)
                            No remote data
                        @else
                            No data yet — Re-test
                        @endif
                    </div>
                </div>
                {{-- RIGHT — Fleet census, provisioning, hidden compatibility hooks. --}}
                <div class="col-12 col-md-6" data-card="available">
                    <div class="fw-semibold mb-2" style="font-size:var(--text-sm);">Fleet census</div>
                    @if (($isHyperv || $isProxmox) && ! $hasVmCounts)
                        <div class="text-muted mb-2" style="font-size:var(--text-xs);" data-available="limited-badge">Limited data — re-test to load VM counts.</div>
                    @endif
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">Remote</span><span class="fw-semibold" data-census="remote">{{ $remoteDisplay }}</span></div>
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">Local ledger</span><span class="fw-semibold" data-census="local">{{ $localTotal ?? '—' }}</span></div>
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">Provisioned VMs</span><span class="fw-semibold" data-census="provisioned">{{ $provisionedTotal ?? '—' }}</span></div>
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">Scheduler load</span><span class="fw-semibold" data-census="load">{{ $schedulerLoad ?? '—' }}</span></div>
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">Cap</span><span class="fw-semibold" data-census="cap">{{ $capDisplay }}</span></div>
                    @if ($hasDrift)
                        <div class="mt-2" data-census="drift-badge">
                            <span class="badge text-bg-warning" style="font-size:var(--text-xs); font-weight:500;">Remote differs from ledger — last poll {{ $vm?->censusCheckedAtHuman ?? $censusCheckedAt ?? 'never' }}</span>
                        </div>
                    @else
                        <div class="mt-2"><span class="badge text-bg-success" style="font-size:var(--text-xs); font-weight:500;">In sync</span></div>
                    @endif
                    @if ($compactSwitches !== [] || $compactTemplates !== [])
                        <div class="mt-2 pt-2" style="border-top:1px solid var(--color-border);">
                            <div class="text-muted mb-1" style="font-size:var(--text-xs); text-transform:uppercase;">Provisioning</div>
                            @if ($compactSwitches !== [])
                                <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                                    <span class="text-muted">Switch</span>
                                    <span class="text-end">
                                        @foreach (array_slice($compactSwitches, 0, 4) as $sw)
                                            <span class="badge text-bg-secondary fw-normal" style="font-size:var(--text-xs);">{{ $sw['name'] }}</span>
                                        @endforeach
                                        @if (count($compactSwitches) > 4)<span class="text-muted">+{{ count($compactSwitches) - 4 }}</span>@endif
                                    </span>
                                </div>
                            @endif
                            @if ($compactTemplates !== [])
                                <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                                    <span class="text-muted">Template</span>
                                    <span class="text-end">
                                        @foreach ($compactTemplates as $tpl)
                                            <span class="badge text-bg-info fw-normal" style="font-size:var(--text-xs);">{{ $tpl['label'] }}@if ($tpl['default']) (default)@endif</span>
                                        @endforeach
                                    </span>
                                </div>
                            @endif
                        </div>
                    @endif
                    {{-- Top tiles own these live values; suppress duplicates but keep the hooks. --}}
                    <div class="d-none" data-available="live-ram"></div>
                    <div class="d-none" data-available="live-storage"></div>
                    <div class="d-none" data-available="live-compute"></div>
                    <div class="d-none" data-card="consumption"></div>
                </div>
                {{-- Full-width: inverse relations (device → inventory items, morph-owned IP leases). --}}
                <div class="col-12 pt-3" style="border-top:1px solid var(--color-border);">
                    <div class="fw-semibold mb-2" style="font-size:var(--text-sm);">Device &amp; IP leases</div>
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            @if ($compactDevice)
                                <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                                    <span class="text-muted">Asset tag</span>
                                    <span class="fw-semibold"><a href="{{ route('admin.devices.show', $compactDevice) }}">{{ $compactDevice->asset_tag }}</a></span>
                                </div>
                                <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                                    <span class="text-muted">Model</span>
                                    <span class="fw-semibold text-end">{{ $compactDevice->model ?? '—' }}</span>
                                </div>
                                @if ($compactDevice->relationLoaded('inventoryItems'))
                                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                                        <span class="text-muted">Inventory items</span>
                                        <span class="fw-semibold">{{ $compactDevice->inventoryItems->count() }}</span>
                                    </div>
                                @endif
                            @elseif ($server->device_id !== null)
                                <div class="text-muted" style="font-size:var(--text-xs);">Linked device #{{ $server->device_id }} was deleted.</div>
                            @else
                                <div class="text-muted" style="font-size:var(--text-xs);">No device linked to this server.</div>
                            @endif
                        </div>
                        <div class="col-12 col-md-6">
                            @if ($compactIps->isEmpty())
                                <div class="text-muted" style="font-size:var(--text-xs);">No IP leases assigned to this server.</div>
                            @else
                                <div class="table-responsive">
                                    <table class="table table-sm table-borderless align-middle mb-0" style="font-size:var(--text-xs);">
                                        <thead><tr><th>IP address</th><th>Type</th><th>Subnet</th><th>VLAN</th><th>Last seen</th></tr></thead>
                                        <tbody>
                                            @foreach ($compactIps as $ip)
                                                <tr>
                                                    <td><a href="{{ route('admin.ip-addresses.show', $ip) }}"><code>{{ $ip->ip_address }}</code></a></td>
                                                    <td><x-adminlte.partials.status-badge :status="$ip->type" variant="subtle" /></td>
                                                    <td class="text-muted">{{ $ip->subnet?->name ?? '—' }}</td>
                                                    <td class="text-muted">{{ $ip->subnet?->vlan ? ($ip->subnet->vlan->name ?: 'VLAN '.$ip->subnet->vlan->vlan_id).' ('.$ip->subnet->vlan->vlan_id.')' : '—' }}</td>
                                                    <td class="text-muted">{{ $ip->last_seen_at?->format('Y-m-d H:i') ?? 'never' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@else
    {{-- Card 1 — Host: hostname + ip + version + latency + single Transport strip. --}}
    <div class="{{ $panelColClass }}">
        <div class="border rounded-3 p-3 h-100" data-card="host" style="border-radius:var(--radius-lg); background: var(--bs-body-bg);">
            <div class="text-muted small mb-1" style="font-size:var(--text-xs); letter-spacing:0.02em; text-transform:uppercase;">Host</div>
            <div class="fw-semibold text-truncate" style="font-size:var(--text-sm);">{{ $hostname ?: $server->ip_address }}</div>
            <div class="d-flex justify-content-between gap-2 mt-1" style="font-size:var(--text-xs);">
                <span class="text-muted">Version</span>
                <span class="fw-semibold">{{ $version !== '' ? $version : '—' }}</span>
            </div>
            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                <span class="text-muted">Latency</span>
                <span class="fw-semibold">{{ $latency !== null ? $latency.' ms' : '—' }}</span>
            </div>
            @if ($isHyperv || $isProxmox)
                <div class="d-flex flex-wrap align-items-center gap-1 mt-2 pt-2 border-top small" data-transport="strip">
                    <span class="text-muted" style="font-size:var(--text-xs); text-transform:uppercase;">Transport</span>
                    <code style="font-size:var(--text-xs);">{{ $vm?->transportHost }}:{{ $vm?->transportPort }}</code>
                    {{-- One security badge: without SSL, a TLS-verify flag says nothing new. --}}
                    @if ($vm?->metaUseSsl !== null)
                        @if ($vm?->metaUseSsl)
                            <span class="badge text-bg-success" style="font-size:var(--text-xs);">SSL</span>
                            @if ($vm?->metaVerifyTls === false)
                                <span class="badge text-bg-warning" style="font-size:var(--text-xs);">Verify TLS off</span>
                            @endif
                        @else
                            <span class="badge text-bg-secondary" style="font-size:var(--text-xs);">No SSL</span>
                        @endif
                    @endif
                    @if ($isProxmox)
                        <span class="badge text-bg-info" style="font-size:var(--text-xs);">{{ $proxmoxAuth }}</span>
                        @if (($vm?->metaVerifyTls ?? null) === false)
                            <span class="badge text-bg-warning" style="font-size:var(--text-xs);">Verify TLS off</span>
                        @endif
                    @endif
                </div>
            @endif
        </div>
    </div>
    {{-- Card 2 — Uptime: uptimeDisplay + bootTime, else labeled SNMP, else frozen empty. --}}
    <div class="{{ $panelColClass }}">
        <div class="border rounded-3 p-3 h-100" data-card="uptime" style="border-radius:var(--radius-lg); background: var(--bs-body-bg);">
            <div class="text-muted small mb-1" style="font-size:var(--text-xs); letter-spacing:0.02em; text-transform:uppercase;">Uptime</div>
            @if ($panelUptimeDisplay)
                <div class="fw-semibold" style="font-size:var(--text-sm);">{{ $panelUptimeDisplay }}</div>
                @if ($panelBootTime)
                    <div class="text-muted small" style="font-size:var(--text-xs);">{{ $isProxmox ? 'Oldest boot' : 'Booted' }} {{ $panelBootTime }}</div>
                @endif
                @if ($isProxmox)
                    <div class="text-muted small" style="font-size:var(--text-xs);">Cluster up (longest node)</div>
                @endif
            @elseif ($panelBootTime)
                <div class="fw-semibold" style="font-size:var(--text-sm);">Booted {{ $panelBootTime }}</div>
            @elseif ($snmpUptime)
                <div class="fw-semibold" style="font-size:var(--text-sm);">{{ $snmpUptime }}</div>
                <div class="text-muted small" style="font-size:var(--text-xs);">SNMP · {{ $snmpSource }} · {{ $snmpCollectedAt }}</div>
            @elseif ($isProxmox)
                <div class="fw-semibold" style="font-size:var(--text-sm);">—</div>
                <div class="text-muted small" style="font-size:var(--text-xs);">No remote data</div>
            @else
                <div class="fw-semibold" style="font-size:var(--text-sm);">—</div>
                <div class="text-muted small" style="font-size:var(--text-xs);">No data yet — Re-test</div>
            @endif
        </div>
    </div>
    {{-- Card 3 — Available: live telemetry + entitlement pools + census, separately labeled. --}}
    <div class="{{ $panelColClass }}">
        <div class="border rounded-3 p-3 h-100" data-card="available" style="border-radius:var(--radius-lg); background: var(--bs-body-bg);">
            <div class="text-muted small mb-1" style="font-size:var(--text-xs); letter-spacing:0.02em; text-transform:uppercase;">Available</div>
            @if ($isStale)
                <div class="alert alert-warning py-1 px-2 mb-2 small" data-available="stale-badge">
                    <i class="bi bi-clock-history me-1"></i>
                    @if ($server->last_checked_at)
                        Live data may be stale — last checked {{ $server->last_checked_at->diffForHumans() }}.
                    @else
                        Live data may be stale — never checked.
                    @endif
                    @if (! empty($freshError))
                        <br>Last refresh failed: {{ $freshError }}
                    @endif
                    Re-test to refresh.
                    <button type="button" class="btn btn-sm btn-outline-warning ms-2" data-retest-proxy="retestBtn">Re-test now</button>
                </div>
            @elseif (($isHyperv || $isProxmox) && ! $hasVmCounts)
                <div class="alert alert-warning py-1 px-2 mb-2 small" data-available="limited-badge">
                    <i class="bi bi-exclamation-triangle me-1"></i>Limited data — re-test to load VM counts.
                </div>
            @endif
            <div class="text-muted small mt-1" style="font-size:var(--text-xs); text-transform:uppercase;">Live</div>
            @unless ($overviewCompact)
            @if ($ramTotal !== null)
                <div class="d-flex justify-content-between gap-2 small mt-1" data-available="live-ram">
                    <span class="text-muted">RAM</span>
                    <span class="fw-semibold">{{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($ramUsed) }} of {{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($ramTotal) }}@if ($ramPct !== null)<span class="fw-normal text-muted"> · {{ $ramPct }}%</span>@endif</span>
                </div>
                @if ($ramPct !== null)
                    <div class="progress mt-1" style="height:6px;" role="progressbar" aria-valuenow="{{ $ramPct }}" aria-valuemin="0" aria-valuemax="100" title="RAM used {{ $ramPct }}%">
                        <div class="progress-bar {{ $ramPct >= 90 ? 'bg-danger' : ($ramPct >= 75 ? 'bg-warning' : 'bg-success') }}" style="width:{{ $ramPct }}%;"></div>
                    </div>
                @endif
            @endif
            @endunless
            @php
                $storageHasTotal = is_numeric($storageTotal) && $storageTotal > 0;
            @endphp
            @if ($overviewCompact || $storageHasTotal || $storageFree !== null)
            @unless ($overviewCompact)
                <div class="d-flex justify-content-between gap-2 small mt-1" data-available="live-storage">
                    <span class="text-muted">Storage</span>
                    @if ($storageHasTotal)
                        <span class="fw-semibold">{{ is_numeric($storageUsed) ? \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($storageUsed) : $storageUsed }} of {{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($storageTotal) }}@if ($storagePct !== null)<span class="fw-normal text-muted"> · {{ $storagePct }}%</span>@endif</span>
                    @else
                        <span class="fw-semibold">{{ is_numeric($storageFree) ? \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($storageFree) : $storageFree }} free</span>
                    @endif
                </div>
                @if ($storageHasTotal && $storagePct !== null)
                    <div class="progress mt-1" style="height:6px;" role="progressbar" aria-valuenow="{{ $storagePct }}" aria-valuemin="0" aria-valuemax="100" title="Storage used {{ $storagePct }}%">
                        <div class="progress-bar {{ $storagePct >= 90 ? 'bg-danger' : ($storagePct >= 75 ? 'bg-warning' : 'bg-success') }}" style="width:{{ $storagePct }}%;"></div>
                    </div>
                @endif
            @endunless
                @if (count($realVolumes) > 1)
                    <div class="mt-1 d-flex flex-column gap-1">
                        @foreach ($realVolumes as $vol)
                            @php
                                $vName = (string) ($vol['name'] ?? $vol['Name'] ?? '?');
                                $vTotal = (int) ($vol['total'] ?? $vol['Total'] ?? 0);
                                $vUsed = (int) ($vol['used'] ?? $vol['Used'] ?? 0);
                                $vFree = (int) ($vol['free'] ?? $vol['Free'] ?? 0);
                                $vPct = $vTotal > 0 ? min(100, round($vUsed / $vTotal * 100)) : null;
                            @endphp
                            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                                <span class="text-muted">{{ $vName }}:</span>
                                <span class="fw-semibold">@if($vPct !== null){{ $vPct }}%@endif<span class="fw-normal text-muted"> · {{ \App\ViewModels\Admin\ServerDetailViewModel::fmtBytes($vFree) }} free</span></span>
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
            @unless ($overviewCompact)
            @if ($isProxmox && ($proxmoxNodeCount !== null || $logicalCpu !== null || $cpuLoadPercent !== null))
                <div class="small mt-1" data-available="live-compute">Compute:
                    @if ($proxmoxNodeCount !== null)<strong>{{ $proxmoxNodeCount }} {{ $proxmoxNodeCount === 1 ? 'node' : 'nodes' }}</strong>@endif
                    @if ($logicalCpu !== null)@if ($proxmoxNodeCount !== null)<span class="text-muted"> · </span>@endif<strong>{{ $logicalCpu }} vCPU</strong>@endif
                    @if ($cpuLoadPercent !== null)<span class="text-muted"> · </span><span>avg load <strong>{{ $cpuLoadPercent }}%</strong></span>@endif
                </div>
            @elseif (! $isProxmox && ($logicalCpu !== null || $cpuLoadPercent !== null))
                <div class="small mt-1" data-available="live-compute">Compute:
                    @if ($logicalCpu !== null)<strong>{{ $logicalCpu }} logical CPUs</strong>@endif
                    @if ($logicalCpu !== null && $cpuLoadPercent !== null)<span class="text-muted"> · </span>@endif
                    @if ($cpuLoadPercent !== null)<span>avg load <strong>{{ $cpuLoadPercent }}%</strong></span>@endif
                </div>
            @endif
            @endunless
            @if ($snmpCpu !== null || $snmpMem !== null || $snmpDisks !== null)
                <div class="text-muted small mt-1" style="font-size:var(--text-xs);">SNMP · {{ $snmpSource }} · {{ $snmpCollectedAt }}</div>
                @if ($snmpCpu !== null)
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">SNMP CPU</span><span class="fw-semibold">{{ $snmpCpu }}%</span></div>
                @endif
                @if ($snmpMem !== null)
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">SNMP memory</span><span class="fw-semibold">{{ $snmpMem }}%</span></div>
                @endif
                @if ($snmpDisks !== null)
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);"><span class="text-muted">SNMP disk</span><span class="fw-semibold">{{ $snmpDisks }}%</span></div>
                @endif
            @endif
            @if (! $hasLive)
                <div class="fw-semibold" style="font-size:var(--text-sm);">—</div>
            @endif
            @if (! empty($poolAvailability))
                <div class="text-muted small mt-2" style="font-size:var(--text-xs); text-transform:uppercase;">Entitlement pools</div>
                @foreach ($poolAvailability as $pool)
                    <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                        <span class="text-muted">{{ $pool['pool_type'] }}@if(trim((string) ($pool['unit'] ?? '')) !== '') ({{ $pool['unit'] }})@endif</span>
                        <span class="fw-semibold">{{ $pool['display'] }} available</span>
                    </div>
                @endforeach
            @endif
            <div class="text-muted small mt-2" style="font-size:var(--text-xs); text-transform:uppercase;">Census</div>
            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                <span class="text-muted">Remote</span>
                <span class="fw-semibold" data-census="remote">{{ $remoteDisplay }}</span>
            </div>
            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                <span class="text-muted">Local ledger</span>
                <span class="fw-semibold" data-census="local">{{ $localTotal ?? '—' }}</span>
            </div>
            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                <span class="text-muted">Provisioned VMs</span>
                <span class="fw-semibold" data-census="provisioned">{{ $provisionedTotal ?? '—' }}</span>
            </div>
            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                <span class="text-muted">Scheduler load</span>
                <span class="fw-semibold" data-census="load">{{ $schedulerLoad ?? '—' }}</span>
            </div>
            <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                <span class="text-muted">Cap</span>
                <span class="fw-semibold" data-census="cap">{{ $capDisplay }}</span>
            </div>
            @if ($hasDrift)
                <div class="mt-2" data-census="drift-badge">
                    <span class="badge text-bg-warning" style="font-size:var(--text-xs); font-weight:500;">Remote differs from ledger — last poll {{ $vm?->censusCheckedAtHuman ?? $censusCheckedAt ?? 'never' }}</span>
                </div>
            @endif
        </div>
    </div>
    {{-- Card 4 — Consumption: metered usage_records rows + legacy quota rows, separately labeled.
         Zero-value rows are dropped (a 0 B quota is a missing setting, not usage) and a
         labeled block disappears with them; both empty means one honest sentence. --}}
    <div class="{{ $panelColClass }}">
        <div class="border rounded-3 p-3 h-100" data-card="consumption" style="border-radius:var(--radius-lg); background: var(--bs-body-bg);">
            <div class="text-muted small mb-1" style="font-size:var(--text-xs); letter-spacing:0.02em; text-transform:uppercase;">Consumption</div>
            @if ($meteredRows === [] && $legacyRows === [])
                <div class="fw-semibold" style="font-size:var(--text-xs);">No usage recorded</div>
            @else
                @if ($meteredRows !== [])
                    <div class="text-muted small mt-1" style="font-size:var(--text-xs); text-transform:uppercase;">Metered</div>
                    @foreach ($meteredRows as $row)
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">{{ $row['label'] }}</span>
                            <span class="fw-semibold">{{ $row['display'] }}</span>
                        </div>
                    @endforeach
                @endif
                @if ($legacyRows !== [])
                    <div class="text-muted small mt-2" style="font-size:var(--text-xs); text-transform:uppercase;">Legacy quota</div>
                    @foreach ($legacyRows as $row)
                        <div class="d-flex justify-content-between gap-2" style="font-size:var(--text-xs);">
                            <span class="text-muted">{{ $row['label'] }}</span>
                            <span class="fw-semibold">{{ $row['display'] }}</span>
                        </div>
                    @endforeach
                @endif
            @endif
        </div>
    </div>
@endif
</div>
{{-- Re-test skeleton: unhidden by re-test JS before fetch so the card never looks frozen. --}}
<div class="retest-skeleton d-none mt-3" aria-hidden="true">
    <div class="placeholder-glow">
        <div class="row g-3">
            @for ($i = 0; $i < 4; $i++)
                <div class="col-6 col-lg-3"><span class="placeholder col-12 rounded-3" style="height:74px; display:block;"></span></div>
            @endfor
        </div>
        <span class="placeholder col-4 mt-2"></span>
    </div>
</div>

@push('js')
<script>
document.addEventListener('click', function (event) {
    var el = event.target && event.target.closest ? event.target.closest('[data-retest-proxy],[data-expand-toggle]') : null;
    if (!el) return;
    if (el.hasAttribute('data-retest-proxy')) {
        var target = document.getElementById(el.getAttribute('data-retest-proxy') || '');
        if (target) target.click();
        return;
    }
    var scope = el.closest('div');
    var selector = el.getAttribute('data-expand-toggle') || '';
    if (!scope || selector === '') return;
    var hidden = scope.querySelectorAll(selector + '.d-none');
    var wasHidden = hidden.length > 0;
    hidden.forEach(function (node) { node.classList.toggle('d-none'); });
    el.textContent = wasHidden ? 'Show less' : (el.getAttribute('data-label-show') || el.textContent);
});
</script>
@endpush
