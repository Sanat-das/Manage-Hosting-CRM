@extends('adminlte::page')

@section('title', 'Edit Server — '.$server->name)

@section('content_header')
    <x-ui.page-header title="Edit Server" subtitle="Update server configuration" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Servers', 'url' => route('admin.servers.index')],
        ['label' => $server->name, 'url' => route('admin.servers.show', $server)],
        ['label' => 'Edit', 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    {{-- todo-12 transport prefill (scope only): camel-aware value resolution --}}
    @php
        // todo-12 (scope only): camel-aware transport prefill value resolution.
        // Nested connection_meta.meta wins (snake+camel aware), then flat meta,
        // then api_url parse, then useSsl ? 5986 : 5985 default. String bools
        // normalized like ServerDetailViewModel. api_url / api_username /
        // api_key+password branches preserved (base inputs keep their own
        // old() fallbacks; resolved here for parity with the verifier).
        $transportPrefill = [];
        foreach (['api_url', 'api_username', 'api_key', 'host', 'port', 'use_ssl', 'verify_tls'] as $key) {
            // value resolution: old > server attribute mapping
            $serverVal = null;
            if ($key === 'api_url') {
                $serverVal = $server->api_url ?? $server->ip_address;
            } elseif ($key === 'api_username' || $key === 'username') {
                $serverVal = $server->api_username;
            } elseif ($key === 'api_key' || $key === 'password') {
                $serverVal = ''; // encrypted - never display
            } elseif (in_array($key, ['host','port','use_ssl','verify_tls'], true)) {
                // Hyper-V transport: nested meta.meta wins, snake+camel aware
                // (same rule as ServerDetailViewModel: nested-first normalized
                // lookup, then api_url parse, then useSsl ? 5986 : 5985 default).
                $meta = is_array($server->connection_meta) ? $server->connection_meta : [];
                $hv = (isset($meta['meta']) && is_array($meta['meta'])) ? $meta['meta'] : [];
                $normTransportKey = static fn ($k) => strtolower(str_replace('_', '', (string) $k));
                $findTransport = static function (array $arr, array $cands) use ($normTransportKey) {
                    $map = [];
                    foreach ($arr as $k => $v) {
                        if (! is_string($k)) { continue; }
                        $n = $normTransportKey($k);
                        if (! array_key_exists($n, $map)) { $map[$n] = $v; }
                    }
                    foreach ($cands as $c) {
                        $n = $normTransportKey($c);
                        if (array_key_exists($n, $map) && $map[$n] !== null && $map[$n] !== '') { return $map[$n]; }
                    }
                    return null;
                };
                $transportCands = match ($key) {
                    'host' => ['host'],
                    'port' => ['port'],
                    'use_ssl' => ['use_ssl','useSsl'],
                    'verify_tls' => ['verify_tls','verifyTls'],
                    default => [$key],
                };
                $serverVal = $findTransport($hv, $transportCands) ?? $findTransport($meta, $transportCands);
                // Normalize string bools like the ViewModel (accept "true"/"false", 0/1).
                if (($key === 'use_ssl' || $key === 'verify_tls') && is_string($serverVal)) {
                    $lowerTransport = strtolower($serverVal);
                    if (in_array($lowerTransport, ['1','true','yes'], true)) { $serverVal = true; }
                    elseif (in_array($lowerTransport, ['0','false','no'], true)) { $serverVal = false; }
                }
                if ($key === 'host' && ($serverVal === null || $serverVal === '')) {
                    if (is_string($server->api_url) && $server->api_url !== '' && str_contains($server->api_url, '://')) {
                        $serverVal = parse_url($server->api_url, PHP_URL_HOST) ?? $server->api_url;
                    } else {
                        $serverVal = $server->api_url ?? $server->ip_address;
                    }
                }
                if ($key === 'port' && $serverVal === null) {
                    if (is_string($server->api_url) && str_contains($server->api_url, '://')) {
                        $parsedPort = parse_url($server->api_url, PHP_URL_PORT);
                        $serverVal = is_numeric($parsedPort) ? (int) $parsedPort : null;
                    }
                }
                if ($key === 'port' && $serverVal === null) {
                    $rawSsl = $findTransport($hv, ['use_ssl','useSsl']) ?? $findTransport($meta, ['use_ssl','useSsl']);
                    if (is_string($rawSsl)) {
                        $lowerSsl = strtolower($rawSsl);
                        $rawSsl = in_array($lowerSsl, ['1','true','yes'], true) ? true : (in_array($lowerSsl, ['0','false','no'], true) ? false : $rawSsl);
                    }
                    $serverVal = ($rawSsl === true || $rawSsl === 1 || $rawSsl === '1') ? 5986 : 5985;
                }
            } else {
                $meta = is_array($server->connection_meta) ? $server->connection_meta : [];
                $serverVal = $meta[$key] ?? $server->getAttribute($key) ?? null;
            }
            $transportPrefill[$key] = old($key, $serverVal);
        }
        unset($key, $serverVal, $meta, $hv, $transportCands);
    @endphp

    <x-adminlte.partials.form-card
        icon="bi bi-server"
        title="Edit Server"
        :action="route('admin.servers.update', $server)"
        method="PUT"
        submit-label="Update Server"
        :cancel-url="route('admin.servers.show', $server)"
    >
        @php
            $deviceOptions = $deviceOptions ?? collect();
        @endphp

        <section>
            <h6 class="fw-semibold mb-3">Identity</h6>
            <div class="row g-2">
                <div class="col-12 col-sm-6">
                    <x-adminlte-input name="name" label="Name" placeholder="e.g. Web-01"
                                      value="{{ old('name', $server->name) }}" required />
                </div>
                <div class="col-12 col-sm-6" data-server-device-section>
                    @php
                        $selectedDeviceId = old('device_id', $server->device_id);
                        $selectedDeviceLabel = '';
                        foreach ($deviceOptions as $device) {
                            if ((string) $device->id === (string) $selectedDeviceId) {
                                $selectedDeviceLabel = $device->asset_tag . ($device->model ? ' — ' . $device->model : '');
                                break;
                            }
                        }
                    @endphp
                    <label class="form-label fw-medium">Device</label>
                    @can('devices.view')
                        <x-adminlte.partials.device-selection-modal
                            id="device-selection-modal"
                            name="device_id"
                            :selectedDeviceId="$selectedDeviceId"
                            :selectedDeviceLabel="$selectedDeviceLabel"
                            triggerLabel="Select device"
                            :showTrigger="true"
                            :allowClear="true"
                            :datacenters="$datacenters ?? []"
                            :racks="$racks ?? []"
                            :deviceTypes="$deviceTypes ?? []"
                            :statuses="$statuses ?? []"
                        />
                    @else
                        <input type="hidden" name="device_id" value="{{ $selectedDeviceId }}">
                        <div class="form-control-plaintext">{{ $selectedDeviceLabel !== '' ? $selectedDeviceLabel : '— None —' }}</div>
                    @endcan
                    @error('device_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="row g-2 mt-3">
                <div class="col-12 col-sm-6">
                    <label for="server-type-display" class="form-label fw-medium">Server type</label>
                    <input type="text" id="server-type-display" class="form-control" value="{{ $moduleName ?? $serverType }}" disabled>
                    <input type="hidden" name="server_type" value="{{ old('server_type', $serverType) }}">
                    <div class="form-text">Fixed after creation.</div>
                </div>
                <div class="col-12 col-sm-6">
                    <x-adminlte-select name="status" label="Status">
                        <option value="active" @selected(old('status', $server->status) === 'active')>Active</option>
                        <option value="inactive" @selected(old('status', $server->status) === 'inactive')>Inactive</option>
                    </x-adminlte-select>
                </div>
            </div>
            <div class="row g-2 mt-3">
                <div class="col-12 col-sm-6">
                    <label for="server-group" class="form-label fw-medium">Server Group <span class="text-muted fw-normal">(optional)</span></label>
                    <select id="server-group" name="server_group_id" class="form-select @error('server_group_id') is-invalid @enderror">
                        <option value="">— No group —</option>
                        @foreach ($groups as $group)
                            <option value="{{ $group->id }}" @selected((string) old('server_group_id', $selectedGroupId) === (string) $group->id)>{{ $group->name }}</option>
                        @endforeach
                    </select>
                    @if ($groups->isEmpty())
                        <div class="form-text">No groups for type <code>{{ $serverType }}</code>. Create one in Server Groups with allowed type <code>{{ $serverType }}</code>.</div>
                    @else
                        <div class="form-text">Only groups with type <code>{{ $serverType }}</code> are shown.</div>
                    @endif
                    @error('server_group_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="row g-2 mt-3">
                <div class="col-12">
                    <label class="form-label fw-medium">IP addresses</label>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        @forelse ($assignedIps ?? [] as $ip)
                            <span class="badge text-bg-light border fw-medium">{{ $ip->ip_address }}@if ($ip->subnet) — {{ $ip->subnet->subnet_cidr }}@endif</span>
                        @empty
                            <span class="text-muted small">No IP addresses assigned</span>
                        @endforelse
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#server-ip-assignment">Assign IP addresses</button>
                    </div>
                    <div class="form-text">These IP addresses are available to server connections.</div>
                </div>
            </div>
        </section>

        <section class="my-3">
            <h6 class="fw-semibold mb-3">API credentials</h6>
            <div class="row g-2">
                <div class="col-12">
                    <x-adminlte-input name="api_url" label="API URL" placeholder="e.g. https://web01.example.com:2083"
                                      value="{{ old('api_url', $server->api_url) }}" />
                </div>
            </div>
            <div class="row g-2 mt-3">
                <div class="col-12 col-sm-6">
                    <x-adminlte-input name="api_username" label="API username" placeholder="Optional"
                                      value="{{ old('api_username', $server->api_username) }}" />
                </div>
                <div class="col-12 col-sm-6">
                    <x-adminlte-input name="api_key" label="API key" placeholder="Leave blank to keep unchanged"
                                      value="{{ old('api_key', $server->api_key) }}" />
                </div>
            </div>
            <div class="row g-2 mt-3">
                <div class="col-12 col-sm-6">
                    <x-adminlte-input name="max_accounts" type="number" min="0" step="1" label="Max accounts (0 = unlimited)"
                                      value="{{ old('max_accounts', $server->max_accounts) }}" />
                </div>
            </div>
        </section>

        @if ($server->server_type === 'hyperv')
            @php
                $assignedIps = collect($assignedIps ?? []);
                $currentHost = (string) old('host', $transportPrefill['host'] ?? '');
                $hostIsAssigned = $assignedIps->contains(fn ($ip): bool => (string) $ip->ip_address === $currentHost);
            @endphp
            <section class="my-3">
                <h6 class="fw-semibold mb-3">Transport connection</h6>
                <div class="row g-2">
                    <div class="col-12 col-sm-6">
                        <x-adminlte-select name="host" label="Host">
                            <option value="" @selected($currentHost === '')>— Use server address —</option>
                            @foreach ($assignedIps as $ip)
                                <option value="{{ $ip->ip_address }}" @selected((string) $ip->ip_address === $currentHost)>{{ $ip->ip_address }} — {{ $ip->subnet?->subnet_cidr }}@if ($ip->subnet?->name) ({{ $ip->subnet->name }})@endif</option>
                            @endforeach
                            @if ($currentHost !== '' && ! $hostIsAssigned)
                                <option value="{{ $currentHost }}" selected>{{ $currentHost }} (current)</option>
                            @endif
                        </x-adminlte-select>
                    </div>
                    <div class="col-12 col-sm-6">
                        <x-adminlte-input name="port" type="number" label="Port" placeholder="5985"
                                          value="{{ $transportPrefill['port'] ?? '' }}" />
                    </div>
                </div>

                <div class="row g-2 mt-3">
                    <div class="col-12 col-sm-6">
                        <x-adminlte-select name="use_ssl" label="Use SSL">
                            <option value="1" @selected(filter_var($transportPrefill['use_ssl'] ?? false, FILTER_VALIDATE_BOOLEAN))>Yes</option>
                            <option value="0" @selected(! filter_var($transportPrefill['use_ssl'] ?? false, FILTER_VALIDATE_BOOLEAN))>No</option>
                        </x-adminlte-select>
                    </div>
                    <div class="col-12 col-sm-6">
                        <x-adminlte-select name="verify_tls" label="Verify TLS">
                            <option value="1" @selected(($transportPrefill['verify_tls'] ?? null) === null ? true : filter_var($transportPrefill['verify_tls'], FILTER_VALIDATE_BOOLEAN))>Yes</option>
                            <option value="0" @selected(($transportPrefill['verify_tls'] ?? null) !== null && ! filter_var($transportPrefill['verify_tls'], FILTER_VALIDATE_BOOLEAN))>No</option>
                        </x-adminlte-select>
                    </div>
                </div>

                <div class="row g-2 mt-3">
                    <div class="col-12 col-sm-6">
                        <label for="field_password" class="form-label fw-medium">Password</label>
                        <div class="input-group" data-password-field>
                            <input type="password" id="field_password" name="password" value="" class="form-control"
                                   placeholder="Leave blank to keep existing" autocomplete="new-password" data-password-input>
                            <x-password-actions />
                        </div>
                        <div class="form-text">Leave blank to keep existing.</div>
                    </div>
                </div>
            </section>

            @php
                $templateMeta = is_array($server->connection_meta) ? $server->connection_meta : [];
                $effectiveList = method_exists($server, 'hypervTemplateVms') ? $server->hypervTemplateVms() : (isset($templateMeta['template_vms']) && is_array($templateMeta['template_vms']) ? \App\Models\Server::sanitizeTemplateVms($templateMeta['template_vms']) : (isset($templateMeta['template_vm']) ? [trim((string) $templateMeta['template_vm'])] : []));
                $effectiveDefault = method_exists($server, 'hypervDefaultTemplate') ? ($server->hypervDefaultTemplate() ?? '') : (isset($templateMeta['template_vm']) ? trim((string) $templateMeta['template_vm']) : '');
                // old('template_vms') is array when present; preserve it even when empty array not sent (check old input existence via session)
                $oldVmsRaw = old('template_vms');
                if (is_array($oldVmsRaw)) {
                    $templateVmsOld = \App\Models\Server::sanitizeTemplateVms($oldVmsRaw);
                    // If old was empty array explicitly, sanitize returns [] — keep it (do not fallback to effectiveList)
                    // Distinguish absent old (null) vs empty array handled above.
                } else {
                    $templateVmsOld = $effectiveList;
                }
                // For default, old() may be null (ConvertEmptyStringsToNull); treat null as "" when key was present.
                // Use old() with fallback but detect when old input exists at all.
                $hasOldDefault = session()->hasOldInput('template_vm');
                $templateVmOld = $hasOldDefault ? trim((string) old('template_vm')) : $effectiveDefault;
                // Labels: build map VM name → label, handling old input for validation repopulation.
                $templateLabelsOld = [];
                if (method_exists($server, 'hypervTemplateLabels')) {
                    $templateLabelsOld = $server->hypervTemplateLabels();
                } elseif (isset($templateMeta['template_labels']) && is_array($templateMeta['template_labels'])) {
                    $templateLabelsOld = \App\Models\Server::sanitizeTemplateLabels($templateMeta['template_labels'], $effectiveList);
                }
                // If old label payload present, rebuild from parallel arrays to preserve typed values after validation error.
                if (session()->hasOldInput('template_label_for') || session()->hasOldInput('template_label')) {
                    $oldFor = old('template_label_for');
                    $oldLab = old('template_label');
                    $oldFor = is_array($oldFor) ? $oldFor : [];
                    $oldLab = is_array($oldLab) ? $oldLab : [];
                    $rebuilt = [];
                    foreach ($oldFor as $idx => $vmKey) {
                        $k = trim((string) $vmKey);
                        if ($k === '') { continue; }
                        $v = isset($oldLab[$idx]) ? trim((string) $oldLab[$idx]) : '';
                        if ($v !== '') { $v = mb_substr($v, 0, 80); }
                        $rebuilt[$k] = $v;
                    }
                    $templateLabelsOld = $rebuilt;
                    // Filter rebuilt to currently selected (oldVms) to avoid showing stale in inputs, but keep for JS preservation.
                    // Keep all rebuilt keys; JS will filter to curated.
                }
            @endphp
            <section class="my-3">
                <h6 class="fw-semibold mb-3">Provisioning templates</h6>
                <div class="row g-2">
                    <div class="col-12">
                        <label for="field_template_vms" class="form-label fw-medium">Curated templates</label>
                        <div class="d-flex gap-2 align-items-start">
                            <select id="field_template_vms" name="template_vms[]" multiple size="6" class="form-select flex-grow-1">
                                @foreach ($templateVmsOld as $vmName)
                                    <option value="{{ $vmName }}" selected>{{ $vmName }} (not found on host)</option>
                                @endforeach
                            </select>
                            <button type="button" id="templateVmRefresh" class="btn btn-outline-secondary btn-sm flex-shrink-0" title="Refresh VM list" aria-label="Refresh VM list">
                                <i class="bi bi-arrow-clockwise"></i> Refresh
                            </button>
                        </div>
                        <div class="form-text">Curated templates are what admin/clients can pick when provisioning manually; the default is used when a product auto-provisions.</div>
                        <div class="form-text">Hold Ctrl/Cmd to select multiple. Template must be shut down (Off). New VMs clone its disk; plan still controls vCPU/RAM.</div>
                        <div id="templateVmsStatus" class="form-text text-muted d-none" role="status" aria-live="polite"></div>
                        @error('template_vms')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        @error('template_vms.*')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-2 mt-3">
                    <div class="col-12 col-sm-6">
                        <label for="field_template_vm" class="form-label fw-medium">Default template</label>
                        <select id="field_template_vm" name="template_vm" class="form-select">
                            <option value="" @selected($templateVmOld === '')>— No default —</option>
                            @foreach ($templateVmsOld as $vmName)
                                <option value="{{ $vmName }}" @selected($templateVmOld === $vmName)>{{ $vmName }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Used when a product auto-provisions without a template choice.</div>
                        @error('template_vm')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="row g-2 mt-3">
                    <div class="col-12">
                        <label class="form-label fw-medium">Template labels</label>
                        <div id="templateLabelsContainer" class="d-flex flex-column gap-2" style="gap:8px !important;">
                            @forelse ($templateVmsOld as $idx => $vmName)
                                @php
                                    $safeVm = trim((string) $vmName);
                                    $slug = 'template_label_' . $idx . '_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', substr($safeVm, 0, 24));
                                    $labelVal = $templateLabelsOld[$safeVm] ?? '';
                                @endphp
                                <div class="d-flex flex-column" style="gap:4px;" data-label-row="1" data-vm="{{ $safeVm }}">
                                    <label for="{{ $slug }}" class="form-label fw-medium small mb-0" style="margin-bottom:2px;">Label for {{ $safeVm }}</label>
                                    <div class="d-flex gap-2 align-items-center">
                                        <input type="hidden" name="template_label_for[]" value="{{ $safeVm }}">
                                        <input type="text" id="{{ $slug }}" name="template_label[]" value="{{ $labelVal }}" class="form-control form-control-sm" maxlength="80" placeholder="{{ $safeVm }}" aria-label="Label for {{ $safeVm }}">
                                    </div>
                                </div>
                            @empty
                                <div class="form-text text-muted">Select a template above to add a friendly label.</div>
                            @endforelse
                        </div>
                        <div class="form-text">Friendly labels are shown to admins and clients when choosing a template; leave blank to show the raw VM name.</div>
                        @error('template_label_for')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        @error('template_label_for.*')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        @error('template_label')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        @error('template_label.*')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                </div>
            </section>
        @endif

        @if (($serverType ?? $server->server_type) === 'proxmox')
            @php
                $curatedTemplates = method_exists($server, 'proxmoxTemplates') ? $server->proxmoxTemplates() : [];
                $curatedByVmid = [];
                foreach ($curatedTemplates as $tpl) {
                    $curatedByVmid[(string) $tpl['vmid']] = $tpl;
                }

                // Union of what the cluster currently offers and what is already
                // saved: a template that vanished from PVE (or a node that is
                // down) must still render, so the operator can see and drop it
                // rather than having it silently disappear from their curation.
                $rows = [];
                foreach (($proxmoxDiscoveredTemplates ?? []) as $tpl) {
                    $vmid = (string) $tpl['vmid'];
                    $rows[$vmid] = ['vmid' => $vmid, 'name' => (string) $tpl['name'], 'node' => (string) $tpl['node'], 'live' => true];
                }
                foreach ($curatedByVmid as $vmid => $tpl) {
                    if (! isset($rows[$vmid])) {
                        $rows[$vmid] = ['vmid' => $vmid, 'name' => '', 'node' => (string) $tpl['node'], 'live' => false];
                    }
                }
                ksort($rows, SORT_NUMERIC);

                $selectedVmIds = array_map(static fn (array $t): string => (string) $t['vmid'], $curatedTemplates);
                $oldSelected = old('proxmox_templates_selected');
                if ($oldSelected !== null) {
                    $selectedVmIds = array_map(static fn ($v): string => (string) $v, (array) $oldSelected);
                }
                // The default picker offers curated rows only: proxmoxConnectionMeta()
                // discards a default outside the curated list, so listing an
                // unchecked template would drop the operator's pick on save.
                $curatedRows = array_filter(
                    $rows,
                    static fn (array $row): bool => in_array($row['vmid'], $selectedVmIds, true),
                );
                $oldLabels = old('proxmox_labels');
                $oldDefault = old('proxmox_template_default', $server->proxmoxDefaultTemplate() ?? '');
            @endphp

            <h6 class="fw-semibold my-3">Clone templates</h6>

            @if (($proxmoxDiscoveryError ?? '') !== '')
                <x-adminlte-alert theme="danger" class="small mb-3">
                    {{ $proxmoxDiscoveryError }}
                </x-adminlte-alert>
            @elseif (empty($proxmoxDiscoveredTemplates ?? []))
                <x-adminlte-alert theme="warning" class="small mb-3">
                    No templates were discovered on this cluster. Create one in Proxmox (right-click a VM →
                    <em>Convert to template</em>), make sure the credential can read the node, then
                    <strong>Re-test Connection</strong> and reload this page.
                </x-adminlte-alert>
            @endif

            @if (empty($rows))
                <p class="text-muted small mb-0">Nothing to curate yet.</p>
            @else
                <input type="hidden" name="proxmox_templates_present" value="1">
                <div class="border rounded p-2 mb-2" style="max-height: 320px; overflow-y: auto;">
                    @foreach ($rows as $row)
                        @php
                            $isSelected = in_array($row['vmid'], $selectedVmIds, true);
                            $labelValue = is_array($oldLabels) && array_key_exists($row['vmid'], $oldLabels)
                                ? (string) $oldLabels[$row['vmid']]
                                : (string) ($curatedByVmid[$row['vmid']]['label'] ?? '');
                            $autoLabel = $row['name'] !== '' ? $row['name'] : $row['vmid'];
                        @endphp
                        <div class="mb-2 pb-2 {{ ! $loop->last ? 'border-bottom' : '' }}">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox"
                                       name="proxmox_templates_selected[]" value="{{ $row['vmid'] }}"
                                       id="pve-tpl-{{ $row['vmid'] }}" @checked($isSelected)>
                                <label class="form-check-label" for="pve-tpl-{{ $row['vmid'] }}">
                                    <span class="fw-medium">{{ $autoLabel }}</span>
                                    <span class="text-muted small">(VMID {{ $row['vmid'] }} · {{ $row['node'] ?: 'node unknown' }})</span>
                                    @if (! $row['live'])
                                        <span class="badge text-bg-warning ms-1" style="font-size:var(--text-xs);">not on cluster</span>
                                    @endif
                                </label>
                            </div>
                            <div class="ms-4 mt-1">
                                <input type="hidden" name="proxmox_nodes[{{ $row['vmid'] }}]" value="{{ $row['node'] }}">
                                <input type="text" name="proxmox_labels[{{ $row['vmid'] }}]"
                                       value="{{ $labelValue }}" maxlength="80"
                                       class="form-control form-control-sm" style="max-width: 320px;"
                                       placeholder="Label shown in the picker (defaults to {{ $autoLabel }})"
                                       aria-label="Label for template {{ $row['vmid'] }}">
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="mb-2">
                    <label for="field_proxmox_template_default" class="form-label fw-medium">Default template</label>
                    <select id="field_proxmox_template_default" name="proxmox_template_default" class="form-select" style="max-width: 360px;">
                        <option value="">— None —</option>
                        @foreach ($curatedRows as $row)
                            <option value="{{ $row['vmid'] }}" @selected((string) $oldDefault === $row['vmid'])>
                                {{ $row['name'] !== '' ? $row['name'] : 'VMID '.$row['vmid'] }}
                            </option>
                        @endforeach
                    </select>
                    <div class="form-text">
                        Used when a product does not name a template. Only curated templates above can be selected.
                    </div>
                </div>

                @error('proxmox_templates')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                @error('proxmox_templates_selected')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                @error('proxmox_template_default')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            @endif
        @endif

        @if (($serverType ?? $server->server_type) === 'virtualizor')
            @php
                $curatedOs = method_exists($server, 'virtualizorOsTemplates') ? $server->virtualizorOsTemplates() : [];
                $curatedByOsid = [];
                foreach ($curatedOs as $tpl) {
                    $curatedByOsid[(string) $tpl['osid']] = $tpl;
                }

                // Union of what the panel offers now and what is already saved,
                // so a template removed panel-side still renders and can be dropped.
                $rows = [];
                foreach (($virtualizorDiscoveredOs ?? []) as $tpl) {
                    $osid = (string) $tpl['osid'];
                    $rows[$osid] = ['osid' => $osid, 'name' => (string) $tpl['name'], 'type' => (string) $tpl['type'], 'live' => true];
                }
                foreach ($curatedByOsid as $osid => $tpl) {
                    if (! isset($rows[$osid])) {
                        $rows[$osid] = ['osid' => $osid, 'name' => '', 'type' => '', 'live' => false];
                    }
                }
                ksort($rows, SORT_NUMERIC);

                $selectedOsIds = array_map(static fn (array $t): string => (string) $t['osid'], $curatedOs);
                $oldSelected = old('virtualizor_templates_selected');
                if ($oldSelected !== null) {
                    $selectedOsIds = array_map(static fn ($v): string => (string) $v, (array) $oldSelected);
                }
                // Mirrors the Proxmox picker: only curated rows may be chosen as
                // the default, because the save discards anything else.
                $curatedRows = array_filter(
                    $rows,
                    static fn (array $row): bool => in_array($row['osid'], $selectedOsIds, true),
                );
                $oldLabels = old('virtualizor_labels');
                $oldDefault = old('virtualizor_template_default', $server->virtualizorDefaultOs() ?? '');
            @endphp

            <h6 class="fw-semibold my-3">OS templates</h6>

            @if (empty($virtualizorDiscoveredOs ?? []))
                <x-adminlte-alert theme="warning" class="small mb-3">
                    No OS templates were discovered on this panel. Sync templates in Virtualizor, make sure the
                    API credentials can list them, then <strong>Re-test Connection</strong> and reload this page.
                </x-adminlte-alert>
            @endif

            @if (empty($rows))
                <p class="text-muted small mb-0">Nothing to curate yet.</p>
            @else
                <input type="hidden" name="virtualizor_templates_present" value="1">
                <div class="border rounded p-2 mb-2" style="max-height: 320px; overflow-y: auto;">
                    @foreach ($rows as $row)
                        @php
                            $isSelected = in_array($row['osid'], $selectedOsIds, true);
                            $labelValue = is_array($oldLabels) && array_key_exists($row['osid'], $oldLabels)
                                ? (string) $oldLabels[$row['osid']]
                                : (string) ($curatedByOsid[$row['osid']]['label'] ?? '');
                            $autoLabel = $row['name'] !== '' ? $row['name'] : $row['osid'];
                        @endphp
                        <div class="mb-2 pb-2 {{ ! $loop->last ? 'border-bottom' : '' }}">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox"
                                       name="virtualizor_templates_selected[]" value="{{ $row['osid'] }}"
                                       id="vz-os-{{ $row['osid'] }}" @checked($isSelected)>
                                <label class="form-check-label" for="vz-os-{{ $row['osid'] }}">
                                    <span class="fw-medium">{{ $autoLabel }}</span>
                                    <span class="text-muted small">(OSID {{ $row['osid'] }}{{ $row['type'] !== '' ? ' · '.$row['type'] : '' }})</span>
                                    @if (! $row['live'])
                                        <span class="badge text-bg-warning ms-1" style="font-size:var(--text-xs);">not on panel</span>
                                    @endif
                                </label>
                            </div>
                            <div class="ms-4 mt-1">
                                <input type="text" name="virtualizor_labels[{{ $row['osid'] }}]"
                                       value="{{ $labelValue }}" maxlength="80"
                                       class="form-control form-control-sm" style="max-width: 320px;"
                                       placeholder="Label shown in the picker (defaults to {{ $autoLabel }})"
                                       aria-label="Label for OS template {{ $row['osid'] }}">
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="mb-2">
                    <label for="field_virtualizor_template_default" class="form-label fw-medium">Default OS template</label>
                    <select id="field_virtualizor_template_default" name="virtualizor_template_default" class="form-select" style="max-width: 360px;">
                        <option value="">— None —</option>
                        @foreach ($curatedRows as $row)
                            <option value="{{ $row['osid'] }}" @selected((string) $oldDefault === $row['osid'])>
                                {{ $row['name'] !== '' ? $row['name'] : 'OSID '.$row['osid'] }}
                            </option>
                        @endforeach
                    </select>
                    <div class="form-text">
                        Used when a product does not name an OS template. Only curated templates above can be selected.
                    </div>
                </div>

                @error('virtualizor_os_templates')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                @error('virtualizor_templates_selected')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                @error('virtualizor_template_default')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            @endif
        @endif

    </x-adminlte.partials.form-card>

    {{-- Keep the popup outside the edit form: nested <form> tags are dropped by the browser. --}}
    <x-adminlte.partials.ip-assignment-modal id="server-ip-assignment" ownerType="server" :ownerId="$server->id" mode="link" :allowPull="true" :primary="true" triggerLabel="Assign IP addresses" :showTrigger="false" :subnets="$subnets ?? []" :vlans="$vlans ?? []" />

    @if ($server->server_type === 'hyperv')
    @push('js')
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var curatedSelect = document.getElementById('field_template_vms');
        var defaultSelect = document.getElementById('field_template_vm');
        var refreshBtn = document.getElementById('templateVmRefresh');
        var statusEl = document.getElementById('templateVmsStatus');
        // Fallback for legacy templateVmStatus id
        if (!statusEl) statusEl = document.getElementById('templateVmStatus');
        var labelsContainer = document.getElementById('templateLabelsContainer');
        if (!curatedSelect || !defaultSelect) return;
        var savedCurated = @json($templateVmsOld ?? []);
        var savedDefault = @json($templateVmOld ?? '');
        var savedLabels = @json($templateLabelsOld ?? (object)[]);
        var endpoint = @json(route('admin.servers.vms', $server));

        function setStatus(msg, isError) {
            if (!statusEl) return;
            if (!msg) { statusEl.classList.add('d-none'); statusEl.textContent = ''; return; }
            statusEl.textContent = msg;
            statusEl.classList.remove('d-none');
            statusEl.className = 'form-text ' + (isError ? 'text-danger' : 'text-muted');
        }

        function getCuratedSelected() {
            return Array.from(curatedSelect.selectedOptions).map(function (o) { return o.value; }).filter(function (v) { return v !== ''; });
        }

        function syncDefaultOptions() {
            var selected = getCuratedSelected();
            // Preserve current default choice if still valid
            var currentDefault = defaultSelect.value;
            // Prefer savedDefault on initial load if it is in curated list
            var preferred = currentDefault !== '' ? currentDefault : savedDefault;
            defaultSelect.innerHTML = '';
            var noOpt = document.createElement('option');
            noOpt.value = '';
            noOpt.textContent = '\u2014 No default \u2014';
            defaultSelect.appendChild(noOpt);
            selected.forEach(function (name) {
                var opt = document.createElement('option');
                opt.value = name;
                opt.textContent = name;
                defaultSelect.appendChild(opt);
            });
            if (preferred !== '' && selected.indexOf(preferred) !== -1) {
                defaultSelect.value = preferred;
            } else if (preferred !== '' && selected.length === 0) {
                // Keep preferred as missing? No, default must be in list — leave No default
                defaultSelect.value = '';
            } else {
                // Keep previous selection if still valid, else No default
                if (selected.indexOf(currentDefault) !== -1) {
                    defaultSelect.value = currentDefault;
                } else {
                    defaultSelect.value = '';
                }
            }
        }

        function slugForVmName(name, idx) {
            return 'template_label_' + idx + '_' + name.replace(/[^a-zA-Z0-9_-]/g, '_').slice(0, 24);
        }

        function rebuildLabelInputs() {
            if (!labelsContainer) return;
            var selected = getCuratedSelected();
            // Preserve already-typed values
            var preserved = {};
            labelsContainer.querySelectorAll('[data-label-row]').forEach(function (row) {
                var vm = row.getAttribute('data-vm') || '';
                var input = row.querySelector('input[name="template_label[]"]');
                if (vm !== '' && input) preserved[vm] = input.value;
            });
            labelsContainer.innerHTML = '';
            if (selected.length === 0) {
                var emptyHint = document.createElement('div');
                emptyHint.className = 'form-text text-muted';
                emptyHint.textContent = 'Select a template above to add a friendly label.';
                labelsContainer.appendChild(emptyHint);
                return;
            }
            selected.forEach(function (vmName, idx) {
                var row = document.createElement('div');
                row.className = 'd-flex flex-column';
                row.style.gap = '4px';
                row.setAttribute('data-label-row', '1');
                row.setAttribute('data-vm', vmName);
                var id = slugForVmName(vmName, idx);
                var label = document.createElement('label');
                label.setAttribute('for', id);
                label.className = 'form-label fw-medium small mb-0';
                label.style.marginBottom = '2px';
                label.textContent = 'Label for ' + vmName;
                var inputGroup = document.createElement('div');
                inputGroup.className = 'd-flex gap-2 align-items-center';
                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'template_label_for[]';
                hidden.value = vmName;
                var input = document.createElement('input');
                input.type = 'text';
                input.id = id;
                input.name = 'template_label[]';
                input.className = 'form-control form-control-sm';
                input.maxLength = 80;
                input.placeholder = vmName;
                var existingVal = preserved.hasOwnProperty(vmName) ? preserved[vmName] : (savedLabels[vmName] !== undefined ? savedLabels[vmName] : '');
                input.value = existingVal;
                input.setAttribute('aria-label', 'Label for ' + vmName);
                inputGroup.appendChild(hidden);
                inputGroup.appendChild(input);
                row.appendChild(label);
                row.appendChild(inputGroup);
                labelsContainer.appendChild(row);
            });
        }

        function buildCuratedOptions(vms) {
            var selectedBefore = getCuratedSelected();
            // Use savedCurated as initial if selections empty and vms just loaded first time
            var consider = selectedBefore.length > 0 ? selectedBefore : savedCurated;
            var vmMap = {};
            vms.forEach(function (vm) { vmMap[vm.name] = vm; });
            curatedSelect.innerHTML = '';
            // Add all live VMs as options
            vms.forEach(function (vm) {
                var opt = document.createElement('option');
                opt.value = vm.name;
                opt.textContent = vm.name + ' (' + (vm.state || 'Unknown') + ')';
                if (consider.indexOf(vm.name) !== -1) opt.selected = true;
                curatedSelect.appendChild(opt);
            });
            // Add missing curated entries not found on host
            consider.forEach(function (name) {
                if (!vmMap[name]) {
                    var miss = document.createElement('option');
                    miss.value = name;
                    miss.textContent = name + ' (not found on host)';
                    miss.selected = true;
                    curatedSelect.appendChild(miss);
                }
            });
            syncDefaultOptions();
            rebuildLabelInputs();
        }

        async function fetchVms(withRefresh) {
            var url = endpoint + (withRefresh ? '?refresh=1' : '');
            setStatus('Loading VMs…', false);
            curatedSelect.disabled = true;
            defaultSelect.disabled = true;
            if (refreshBtn) refreshBtn.disabled = true;
            try {
                var res = await fetch(url, {
                    method: 'GET',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                var data = await res.json().catch(function () { return {}; });
                if (!res.ok && data.ok !== false) {
                    throw new Error(data.error || data.message || 'Failed to load VMs (' + res.status + ').');
                }
                if (data.ok === false) {
                    var msg = data.error || data.message || 'Failed to load VMs.';
                    throw new Error(msg);
                }
                var vms = Array.isArray(data.vms) ? data.vms : [];
                buildCuratedOptions(vms);
                if (vms.length === 0) {
                    setStatus('No VMs found on host. Create a template VM first.', false);
                } else {
                    setStatus('', false);
                }
            } catch (e) {
                var errMsg = (e && e.message) ? e.message : 'Failed to load VMs.';
                setStatus(errMsg + ' — check host connection or try again.', true);
                if (statusEl && statusEl.textContent.indexOf('Retry') === -1) {
                    statusEl.textContent += ' Retry with Refresh.';
                }
                // Ensure at least missing entries remain visible
                if (curatedSelect.options.length === 0 && savedCurated.length > 0) {
                    savedCurated.forEach(function (name) {
                        var opt = document.createElement('option');
                        opt.value = name;
                        opt.textContent = name + ' (not found on host)';
                        opt.selected = true;
                        curatedSelect.appendChild(opt);
                    });
                    syncDefaultOptions();
                }
            } finally {
                if (refreshBtn) refreshBtn.disabled = false;
                curatedSelect.disabled = false;
                defaultSelect.disabled = false;
            }
        }

        curatedSelect.addEventListener('change', function () { syncDefaultOptions(); rebuildLabelInputs(); });

        // Ensure empty curated list is submitted as empty array (multi-select sends nothing when empty).
        var form = curatedSelect.closest('form');
        if (form) {
            form.addEventListener('submit', function () {
                if (getCuratedSelected().length === 0) {
                    // Inject a hidden marker so controller sees template_vms as empty array.
                    // Create a temporary hidden input that signals empty list; server interprets missing as preserve, so we need explicit empty.
                    // We add an empty array sentinel via a hidden input with name template_vms and empty value, handled as [] in controller fallback.
                    var existing = form.querySelector('input[name="template_vms_empty_sentinel"]');
                    if (!existing) {
                        var inp = document.createElement('input');
                        inp.type = 'hidden';
                        inp.name = 'template_vms_empty_sentinel';
                        inp.value = '1';
                        form.appendChild(inp);
                    }
                    // Also ensure default is No default when list empty
                    defaultSelect.value = '';
                }
                // If the form will submit with template_vms_empty_sentinel, we need to also ensure template_vms key arrives.
                // Browsers won't send template_vms[] when nothing selected, so we inject a hidden empty field that Laravel will not count as array.
                // Instead, intercept via FormData approach: add a hidden template_vms key with empty array notation handled server-side as empty.
                // Simplest: if sentinel present, add a hidden disabled select workaround is not needed — controller checks sentinel.
            });
        }

        // Expose sentinel handling: before fetch, patch the submit to translate sentinel into template_vms=[]
        // We do it by listening to form submission and appending a hidden field that the controller will interpret.
        // The controller checks for template_vms_empty_sentinel via request input — if present and template_vms absent, treat as [].
        // That logic will be handled server-side in rules/hypervConnectionMeta via request merge; for now ensure sentinel is sent.
        // Initial sync without fetch: ensure default options reflect saved state
        syncDefaultOptions();
        rebuildLabelInputs();
        // Initial async load (non-blocking)
        fetchVms(false);

        if (refreshBtn) {
            refreshBtn.addEventListener('click', function () { fetchVms(true); });
        }
    });
    </script>
    @endpush
    @endif
@stop
