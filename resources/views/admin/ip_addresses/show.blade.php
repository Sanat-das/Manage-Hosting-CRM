@extends('adminlte::page')

@section('title', 'IP Address — '.$ipAddress->ip_address)

@section('content_header')
    <x-ui.page-header title="{{ $ipAddress->ip_address }}" subtitle="View IP address details" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'IP Addresses', 'url' => route('admin.ip-addresses.index')],
        ['label' => $ipAddress->ip_address, 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />
    @if ($errors->has('assign')) <x-adminlte-alert theme="danger" dismissible>{{ $errors->first('assign') }}</x-adminlte-alert> @endif

    @php
        $ownerOptions = [];

        foreach ($hostingAccounts as $ha) {
            $ownerOptions[] = [
                'value' => 'hosting_account:'.$ha->id,
                'label' => '#'.$ha->id.' — '.($ha->host_domain ?? 'no domain').' — '.($ha->customer->user->company ?? ($ha->customer->user->first_name ?? '')).' ('.($ha->product->name ?? '—').')',
            ];
        }

        foreach ($servers as $server) {
            $ownerOptions[] = [
                'value' => 'server:'.$server->id,
                'label' => '#'.$server->id.' — '.$server->name,
            ];
        }

        foreach ($inventoryItems as $item) {
            $ownerOptions[] = [
                'value' => 'inventory_item:'.$item->id,
                'label' => '#'.$item->id.' — '.($item->name ?: $item->asset_tag),
            ];
        }

        foreach ($devices as $device) {
            $ownerOptions[] = [
                'value' => 'device:'.$device->id,
                'label' => $device->asset_tag.' (#'.$device->id.')',
            ];
        }

        foreach ($customers as $customer) {
            $ownerOptions[] = [
                'value' => 'customer:'.$customer->id,
                'label' => '#'.$customer->id.' — '.$customer->full_name,
            ];
        }

        foreach ($serviceInstances as $service) {
            $ownerOptions[] = [
                'value' => 'service_instance:'.$service->id,
                'label' => '#'.$service->id.' — '.($service->domain ?: $service->service_tag),
            ];
        }
    @endphp

    <div class="d-flex justify-content-end gap-2 mb-3">
        <a href="{{ route('admin.ip-addresses.edit', $ipAddress) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil me-1"></i> Edit</a>
        @if ($ipAddress->assigned_to_type || $ipAddress->device_id)
            <button type="button" class="btn btn-sm btn-warning" data-bs-toggle="modal" data-bs-target="#release-ip-modal">
                <i class="bi bi-box-arrow-right me-1"></i> Release Assignment
            </button>
        @endif
    </div>

    <div class="row">
        <div class="col-lg-7">
            <x-adminlte-card icon="bi bi-info-circle" title="Details">
                <table class="table table-sm table-borderless mb-0">
                    <tbody>
                        <tr><th class="text-muted w-25">IP Address</th><td><strong>{{ $ipAddress->ip_address }}</strong></td></tr>
                        <tr><th class="text-muted">Version</th><td><span class="badge text-bg-info">IPv{{ $ipAddress->ip_version }}</span></td></tr>
                        <tr><th class="text-muted">Status</th><td><x-adminlte.partials.status-badge :status="$ipAddress->status" /> <span class="text-muted small ms-2">Derived from assignment — use Assign/Release to change</span></td></tr>
                        <tr><th class="text-muted">Assigned To</th><td>
                            @php $owner = $ownerViews->get($ipAddress->id); @endphp
                            @if ($owner)
                                @if ($owner['url'])
                                    <a href="{{ $owner['url'] }}" class="text-decoration-none">
                                        <span class="badge {{ $owner['badge'] }}">{!! $owner['icon'] !!}{{ $owner['type_label'] }}</span>
                                        <div class="small mt-1 text-primary">
                                            <strong>{{ $owner['name'] }}</strong>
                                            @foreach ($owner['details'] as $detail)
                                                <span class="text-muted">— {{ $detail }}</span>
                                            @endforeach
                                            <i class="bi bi-box-arrow-up-right ms-1" style="font-size: var(--text-xs)"></i>
                                        </div>
                                    </a>
                                @else
                                    <span class="badge {{ $owner['badge'] }}">{!! $owner['icon'] !!}{{ $owner['type_label'] }}</span>
                                    <div class="small mt-1 text-muted">
                                        <strong>{{ $owner['name'] }}</strong>
                                        @foreach ($owner['details'] as $detail)
                                            <span class="text-muted">— {{ $detail }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            @else
                                <span class="text-muted">— Unassigned (available)</span>
                            @endif
                        </td></tr>
                        <tr><th class="text-muted">Subnet</th><td>{{ $ipAddress->subnet?->subnet_cidr ? $ipAddress->subnet->subnet_cidr.' ('.$ipAddress->subnet->name.')' : '—' }}</td></tr>
                        <tr><th class="text-muted">VLAN</th><td>{{ $ipAddress->subnet?->vlan?->name ? $ipAddress->subnet->vlan->name.' (ID '.$ipAddress->subnet->vlan->vlan_id.')' : '—' }}</td></tr>
                        <tr><th class="text-muted">Device</th><td>
                            @if ($ipAddress->device)
                                <a href="{{ route('admin.devices.show', $ipAddress->device) }}" class="text-decoration-none">
                                    <span class="badge text-bg-secondary"><i class="bi bi-hdd-stack me-1"></i>{{ $ipAddress->device->asset_tag }}</span>
                                    <i class="bi bi-box-arrow-up-right ms-1" style="font-size: var(--text-xs)"></i>
                                </a>
                            @else
                                —
                            @endif
                        </td></tr>
                        <tr><th class="text-muted">PTR Record</th><td>{{ $ipAddress->ptr_record ?? '—' }}</td></tr>
                        <tr><th class="text-muted">Notes</th><td>{{ $ipAddress->notes ?? '—' }}</td></tr>
                        <tr><th class="text-muted">Last Seen</th><td>{{ $ipAddress->last_seen_at?->diffForHumans() ?? '—' }}</td></tr>
                    </tbody>
                </table>
            </x-adminlte-card>
        </div>
        <div class="col-lg-5">
            @if ($ipAddress->assigned_to_type || $ipAddress->device_id)
                <x-adminlte-card icon="bi bi-link-45deg" title="Assignment" theme="warning">
                    <p class="small text-muted mb-2">This IP is currently <strong>assigned</strong>. Releasing it will clear the owner link, set <code>type</code> to <code>available</code> and status will become <span class="badge text-bg-success">available</span>.</p>
                    <button type="button" class="btn btn-warning w-100" data-bs-toggle="modal" data-bs-target="#release-ip-modal"><i class="bi bi-box-arrow-right me-1"></i> Release IP — make available</button>
                </x-adminlte-card>
            @else
                <x-adminlte-card icon="bi bi-link-45deg" title="Assign to Owner" theme="primary">
                    <p class="small text-muted mb-3">Assign this IP to an owner. Status will automatically change to <span class="badge text-bg-primary">assigned</span> and an entry will be written to <code>ip_allocation_history</code>.</p>
                    <x-adminlte.partials.ip-assignment-modal id="ip-detail-assignment" :ownerId="null" mode="assign" :allowPull="true" triggerLabel="Assign an IP" :ownerOptions="$ownerOptions" :vlans="$vlans ?? []" />
                </x-adminlte-card>
            @endif

            @if ($history->isNotEmpty())
                <x-adminlte-card icon="bi bi-clock-history" title="Recent Allocation History">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>When</th><th>Action</th><th>Notes</th></tr></thead>
                            <tbody>
                                @foreach ($history as $h)
                                    <tr>
                                        <td class="small text-muted">{{ \Carbon\Carbon::parse($h->changed_at)->diffForHumans() }}</td>
                                        <td><span class="badge text-bg-secondary">{{ $h->action }}</span></td>
                                        <td class="small">{{ $h->notes ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-adminlte-card>
            @endif
        </div>
    </div>

    @if ($ipAddress->assigned_to_type || $ipAddress->device_id)
        <x-adminlte.partials.confirm-modal
            id="release-ip-modal"
            title="Release IP address"
            :message="'Release ' . $ipAddress->ip_address . '? This clears the owner link and sets the status to available.'"
            method="POST"
            :action="route('admin.ip-addresses.release', $ipAddress)"
            confirm-label="Release IP"
            confirm-theme="warning"
        />
    @endif
@stop
