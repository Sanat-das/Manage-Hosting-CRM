@extends('adminlte::page')

@section('title', $hostingAccount->host_name)

@section('content_header')
    <x-ui.page-header title="{{ $hostingAccount->host_name }}" subtitle="View product/service details" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Hosting & Services', 'url' => route('admin.hosting.index')],
        ['label' => '#'.$hostingAccount->id, 'active' => true],
    ]" />
@stop

@php
    $activeTab = (string) request()->query('tab', 'info');
    $tabs = [
        ['id' => 'info', 'label' => 'Info', 'icon' => 'bi bi-info-circle'],
        ['id' => 'billing', 'label' => 'Billing', 'icon' => 'bi bi-credit-card'],
        ['id' => 'domain', 'label' => 'Domain', 'icon' => 'bi bi-globe'],
        ['id' => 'history', 'label' => 'History', 'icon' => 'bi bi-clock-history', 'badge' => count($audit)],
        ['id' => 'notes', 'label' => 'Notes', 'icon' => 'bi bi-sticky', 'badge' => isset($notes) ? $notes->count() : 0],
    ];
@endphp

@section('content')
    <x-adminlte.partials.flash-alert />

    {{-- Account header — username is legacy/module-managed, show ID + product --}}
    <x-adminlte-card>
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="d-flex align-items-center justify-content-center rounded-circle bg-primary text-white"
                 style="width: 56px; height: 56px; font-size: 1.25rem; flex-shrink: 0;">
                #{{ $hostingAccount->id }}
            </div>
            <div class="flex-grow-1">
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <h4 class="mb-0">{{ $hostingAccount->host_name }}</h4>
                    <span class="text-muted">#{{ $hostingAccount->id }}</span>
                    <x-adminlte.partials.status-badge :status="$hostingAccount->status" />
                    @if ($hostingAccount->domain)
                        <span class="badge text-bg-info">{{ $hostingAccount->domain }}</span>
                    @endif
                    @if ($hostingAccount->product)
                        <span class="badge text-bg-secondary">{{ $hostingAccount->product->name }}</span>
                    @endif
                </div>
                <div class="text-muted mt-1">
                    @if ($hostingAccount->customer)
                        <i class="bi bi-person me-1"></i>
                        <a href="{{ route('admin.customers.show', $hostingAccount->customer_id) }}">
                            {{ $hostingAccount->customer->full_name }}
                        </a>
                        <span class="mx-2">|</span>
                    @endif
                    <i class="bi bi-box-seam me-1"></i>{{ $hostingAccount->product?->name ?? 'No package' }}
                    @if ($hostingAccount->server)
                        <span class="mx-2">|</span>
                        <i class="bi bi-server me-1"></i>
                        <a href="{{ route('admin.servers.show', $hostingAccount->server_id) }}">
                            {{ $hostingAccount->server->name }}
                        </a>
                    @endif
                </div>
            </div>
            <div class="d-flex gap-2">
                @can('hosting.manage')
                    <a href="{{ route('admin.hosting.edit', $hostingAccount) }}" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-pencil me-1"></i> Edit
                    </a>
                    @if ($hostingAccount->status !== 'terminated')
                        <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal"
                                data-bs-target="#terminate-hosting-modal">
                            <i class="bi bi-trash me-1"></i> Terminate
                        </button>
                    @endif
                    @if ($hostingAccount->status !== 'terminated' && $hostingAccount->order)
                        @php
                            $upgradeOrder = $hostingAccount->order;
                            $upgradeEligible = $upgradeOrder->status === \App\Models\Order::STATUS_ACTIVE
                                && (\App\Models\Order::CYCLE_MONTHS[(string) $upgradeOrder->billing_cycle] ?? 0) > 0
                                && (bool) \App\Support\AppSettings::get('product_enable_upgrades', '1')
                                && $hostingAccount->product !== null
                                && $hostingAccount->product->upgradeableTo()->whereHas('toProduct', fn ($q) => $q->where('status', 'active'))->exists();
                        @endphp
                        @if ($upgradeEligible)
                            <a href="{{ route('admin.orders.upgrade', $upgradeOrder) }}" class="btn btn-sm btn-outline-success">
                                <i class="bi bi-arrow-up-circle me-1"></i> Upgrade/Downgrade
                            </a>
                        @endif
                    @endif
                @endcan
            </div>
        </div>
    </x-adminlte-card>

    {{-- Latest failed provisioning action — read-only operator context. --}}
    @if ($latestProvisioningEvent?->status === 'failed')
        @php
            $failedEventResult = is_array($latestProvisioningEvent->result) ? $latestProvisioningEvent->result : [];
            $failedEventError = $latestProvisioningEvent->last_error ?: ($failedEventResult['error'] ?? null);
        @endphp
        <div class="alert alert-danger py-2 px-3 d-flex flex-wrap align-items-center gap-2" role="alert">
            <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
            <span>Last {{ $latestProvisioningEvent->event_type }} failed</span>
            @if (! empty($failedEventError))<code>{{ $failedEventError }}</code>@endif
            <a class="btn btn-sm btn-outline-danger ms-auto" href="{{ route('admin.provisioning-events.show', $latestProvisioningEvent) }}">View event</a>
        </div>
    @endif

    {{-- Metric row --}}
    <x-adminlte.partials.metric-cards :items="[
        ['title' => $hostingAccount->disk_used.' / '.$hostingAccount->disk_quota.' MB', 'text' => 'Disk Usage', 'icon' => 'bi bi-hdd', 'theme' => 'primary'],
        ['title' => $hostingAccount->bandwidth_used.' / '.$hostingAccount->bandwidth_quota.' MB', 'text' => 'Bandwidth Usage', 'icon' => 'bi bi-arrow-down-up', 'theme' => 'info'],
        ['title' => $hostingAccount->product?->group?->name ?? 'none', 'text' => 'Package Group', 'icon' => 'bi bi-box-seam', 'theme' => 'success'],
        ['title' => $hostingAccount->server?->name ?? 'Unassigned', 'text' => 'Server', 'icon' => 'bi bi-server', 'theme' => 'warning'],
    ]" />

    {{-- Tabbed detail --}}
    <x-adminlte-card>
        <x-adminlte.partials.detail-tabs :tabs="$tabs" :active-tab="$activeTab">
            {{-- Info --}}
            <div class="tab-pane fade {{ $activeTab === 'info' ? 'show active' : '' }}" id="info" role="tabpanel" aria-labelledby="info-tab">
                <div class="row">
                    <div class="col-md-6">
                        <table class="table table-sm table-borderless">
                            <tbody>
                                {{-- Username removed: credentials are module-managed (e.g. Windows Server RDP “Administrator”) --}}
                                <tr><th class="w-25 text-muted">Host name</th><td>{{ $hostingAccount->host_name }}</td></tr>
                                <tr><th class="text-muted">Domain</th><td>{{ $hostingAccount->domain ?? '—' }}</td></tr>
                                <tr>
                                    <th class="text-muted">Customer</th>
                                    <td>
                                        @if ($hostingAccount->customer)
                                            <a href="{{ route('admin.customers.show', $hostingAccount->customer) }}">{{ $hostingAccount->customer->full_name }}</a>
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr><th class="text-muted">Product / Package</th><td>{{ $hostingAccount->product?->name ?? '—' }}</td></tr>
                                <tr>
                                    <th class="text-muted">Server</th>
                                    <td>
                                        @if ($hostingAccount->server)
                                            <a href="{{ route('admin.servers.show', $hostingAccount->server) }}">{{ $hostingAccount->server->name }}</a>
                                        @else
                                            Unassigned
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <th class="text-muted">IP address</th>
                                    <td>
                                        @forelse ($assignedIps as $ip)
                                            <div class="mb-2">
                                                <a href="{{ route('admin.ip-addresses.show', $ip) }}" class="text-decoration-none"><code>{{ $ip->ip_address }}</code></a>
                                                <x-adminlte.partials.status-badge :status="$ip->status" />
                                                @if ($ip->subnet?->vlan)
                                                    <span class="badge text-bg-secondary ms-1" title="VLAN">{{ $ip->subnet->vlan->name }} ({{ $ip->subnet->vlan->vlan_id }})</span>
                                                @endif
                                                @php
                                                    $ipMeta = collect(array_filter([
                                                        $ip->subnet?->name ? 'Subnet: '.$ip->subnet->name.' ('.$ip->subnet->subnet_cidr.')' : null,
                                                        $ip->ptr_record ? 'PTR: '.$ip->ptr_record : null,
                                                    ]))->implode(' · ');
                                                @endphp
                                                @if ($ipMeta !== '')
                                                    <span class="text-muted small d-block">{{ $ipMeta }}</span>
                                                @endif
                                            </div>
                                        @empty
                                            —
                                        @endforelse
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <table class="table table-sm table-borderless">
                            <tbody>
                                {{-- Username prefix removed: credentials are module-managed --}}
                                <tr><th class="w-25 text-muted">Order</th><td>{{ $hostingAccount->order_id ? '#'.$hostingAccount->order_id : '—' }}</td></tr>
                                <tr><th class="text-muted">Created</th><td>{{ $hostingAccount->created_at?->format('M j, Y H:i') }}</td></tr>
                                <tr><th class="text-muted">Last updated</th><td>{{ $hostingAccount->updated_at?->format('M j, Y H:i') }}</td></tr>
                                @if ($hostingAccount->suspended_at)
                                    <tr><th class="text-muted">Suspended at</th><td>{{ $hostingAccount->suspended_at->format('M j, Y H:i') }}</td></tr>
                                @endif
                                @if ($hostingAccount->suspended_reason)
                                    <tr><th class="text-muted">Suspension reason</th><td>{{ $hostingAccount->suspended_reason }}</td></tr>
                                @endif
                                @if ($hostingAccount->notes)
                                    <tr><th class="text-muted">Admin notes</th><td>{{ $hostingAccount->notes }}</td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                </div>

                {{-- Package resources panel: product + group + attached option groups (EAV) --}}
                @if ($hostingAccount->product)
                    <div class="row mt-2">
                        <div class="col-12">
                            <div class="border rounded p-3">
                                <h6 class="text-primary mb-3">
                                    <i class="bi bi-box-seam me-1"></i>
                                    Package resources
                                </h6>
                                <div class="row">
                                    <div class="col-md-6">
                                        <table class="table table-sm table-borderless mb-0">
                                            <tbody>
                                                <tr><th class="w-25 text-muted">Package</th><td>{{ $hostingAccount->product->name }}</td></tr>
                                                <tr>
                                                    <th class="text-muted">Group</th>
                                                    <td>
                                                        @if ($packageSnapshot !== null)
                                                            {{ $packageSnapshot['product_group_name'] ?? '—' }}
                                                        @else
                                                            {{ $hostingAccount->product->group?->name ?? '—' }}
                                                        @endif
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <th class="text-muted">Provisioning module</th>
                                                    <td>
                                                        @if ($packageSnapshot !== null)
                                                            {{ ucfirst($packageSnapshot['provisioning_module'] ?? 'manual') }}
                                                        @else
                                                            {{ ucfirst($hostingAccount->product->provisioning_module ?? 'manual') }}
                                                        @endif
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="col-md-6">
                                        @if ($packageSnapshot !== null)
                                            @php $snapshotOptions = $packageSnapshot['options'] ?? []; @endphp
                                            @if (count($snapshotOptions) > 0)
                                                <table class="table table-sm table-borderless mb-0">
                                                    <tbody>
                                                        @foreach ($snapshotOptions as $option)
                                                            <tr>
                                                                <th class="w-25 text-muted">{{ $option['group'] ?? '—' }}</th>
                                                                <td>
                                                                    @if (! empty($option['selected']))
                                                                        {{ is_array($option['selected']) ? implode(', ', $option['selected']) : $option['selected'] }}
                                                                        @if (($option['customer_editable'] ?? false) === true)
                                                                            <span class="text-muted small">(customer editable)</span>
                                                                        @endif
                                                                    @else
                                                                        {{ is_array($option['values'] ?? null) ? implode(', ', $option['values']) : '—' }}
                                                                    @endif
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            @else
                                                <p class="text-muted mb-0">No configurable options were captured for this package.</p>
                                            @endif
                                        @elseif ($hostingAccount->product->options->isNotEmpty())
                                            <table class="table table-sm table-borderless mb-0">
                                                <tbody>
                                                    @foreach ($hostingAccount->product->options as $option)
                                                        <tr>
                                                            <th class="w-25 text-muted">{{ $option->name }}</th>
                                                            <td>{{ $option->values->isNotEmpty() ? $option->values->pluck('label')->implode(', ') : '—' }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        @else
                                            <p class="text-muted mb-0">No configurable options are attached to this package.</p>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Module capability panels (e.g. Windows Server SNMP) --}}
                @if (! empty($modulePanels))
                    @foreach ($modulePanels as $panel)
                        <div class="row mt-2">
                            <div class="col-12">
                                @include($panel['view'], $panel['data'])
                            </div>
                        </div>
                    @endforeach
                @endif

                {{-- Module account tools (RDP console, SSH terminal, settings
                     modals, password reveal): contributed per module via the
                     HostingAccountToolsProvider capability; every active module
                     enabled on this product renders its own section. --}}
                @if (! empty($moduleTools))
                    @foreach ($moduleTools as $tool)
                        <div class="row mt-2">
                            <div class="col-12">
                                @include($tool['view'], $tool['data'])
                            </div>
                        </div>
                    @endforeach
                @endif

            </div>

            {{-- Billing --}}
            <div class="tab-pane fade {{ $activeTab === 'billing' ? 'show active' : '' }}" id="billing" role="tabpanel" aria-labelledby="billing-tab">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="text-muted mb-0"><i class="bi bi-credit-card me-1"></i> Billing details</h6>
                    @can('hosting.manage')
                        <a href="{{ route('admin.hosting.edit', ['hostingAccount' => $hostingAccount, 'tab' => 'billing']) }}" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-pencil me-1"></i> Edit billing info
                        </a>
                    @endcan
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <table class="table table-sm table-borderless mb-3">
                            <tbody>
                                <tr><th class="w-25 text-muted">Recurring amount</th><td>{{ $recurringAmount !== null ? '$'.number_format($recurringAmount, 2) : '—' }}</td></tr>
                                <tr><th class="text-muted">Billing cycle</th><td>{{ ucfirst(str_replace('_', ' ', $order?->billing_cycle ?? $hostingAccount->product?->billing_cycle ?? 'none')) }}</td></tr>
                                <tr><th class="text-muted">Next due date</th><td>{{ $hostingAccount->next_due_date?->format('M j, Y') ?? '—' }}</td></tr>
                                @if ($order && (int) $order->quantity > 1)
                                    <tr><th class="text-muted">Quantity</th><td>{{ $order->quantity }}</td></tr>
                                @endif
                                <tr>
                                    <th class="text-muted">Order</th>
                                    <td>
                                        @if ($order)
                                            <a href="{{ route('admin.orders.show', $order) }}">{{ $order->order_no }}</a>
                                            <x-adminlte.partials.status-badge :status="$order->status" class="ms-1" />
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr><th class="text-muted">Order total</th><td>{{ $order ? '$'.number_format((float) $order->total, 2) : '—' }}</td></tr>
                                <tr><th class="text-muted">Payment method</th><td>{{ $order?->payment_method ? ucfirst(str_replace('_', ' ', $order->payment_method)) : '—' }}</td></tr>
                                <tr><th class="text-muted">Subscription ID</th><td><code>{{ $order?->subscription_id ?? '—' }}</code></td></tr>
                                <tr><th class="text-muted">Next billing date</th><td>{{ $order?->next_billing_date?->format('M j, Y') ?? '—' }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted mb-2"><i class="bi bi-receipt me-1"></i> Invoices</h6>
                        @if ($invoices->isEmpty())
                            <p class="text-muted mb-0">No invoices linked to this order.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr><th>Invoice</th><th>Status</th><th class="text-end">Total</th><th>Due</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($invoices as $invoice)
                                            <tr>
                                                <td><a href="{{ route('admin.invoices.show', $invoice) }}">{{ $invoice->invoice_no }}</a></td>
                                                <td><x-adminlte.partials.status-badge :status="$invoice->status" /></td>
                                                <td class="text-end">${{ number_format((float) $invoice->total, 2) }}</td>
                                                <td class="text-muted">{{ $invoice->due_date?->format('M j, Y') ?? '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Add-ons attached to this service's order (editable here,
                     WHMCS-style: the order is a one-time purchase record). --}}
                @php
                    $billingCycleLabels = [
                        'monthly' => 'Monthly',
                        'quarterly' => 'Quarterly',
                        'semi_annual' => 'Semi-Annual',
                        'annual' => 'Annual',
                        'biennial' => 'Biennial',
                        'one_time' => 'One Time',
                    ];
                    $serviceAddons = $order?->items?->whereNotNull('product_addon_id') ?? collect();
                @endphp
                @if ($serviceAddons->isNotEmpty())
                    <div class="mt-4">
                        <h6 class="text-muted mb-2"><i class="bi bi-puzzle me-1"></i> Add-ons</h6>
                        <div class="table-responsive">
                            <table class="table table-grid align-middle m-0">
                                <thead>
                                    <tr>
                                        <th>Add-on</th>
                                        <th>Cycle</th>
                                        <th class="text-end">Qty</th>
                                        <th class="text-end">Unit price</th>
                                        <th>Next billing</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($serviceAddons as $item)
                                        <tr>
                                            <td>{{ $item->product_name }}</td>
                                            <td>{{ $billingCycleLabels[$item->billing_cycle] ?? ucfirst(str_replace('_', ' ', (string) $item->billing_cycle)) }}</td>
                                            <td class="text-end">{{ $item->quantity }}</td>
                                            <td class="text-end">₹{{ number_format((float) $item->unit_price, 2) }}</td>
                                            <td>
                                                @if ($item->next_billing_date)
                                                    {{ $item->next_billing_date->format('M j, Y') }}
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                            <td class="text-end">
                                                @can('orders.edit')
                                                    <a href="{{ route('admin.orders.addons.edit', [$order, $item]) }}"
                                                       class="btn btn-sm btn-outline-primary me-1">
                                                        <i class="bi bi-pencil me-1"></i>Edit
                                                    </a>
                                                @endcan
                                                @if ($item->next_billing_date)
                                                    @can('orders.edit')
                                                        <form method="POST" action="{{ route('admin.orders.addons.destroy', [$order, $item]) }}" class="d-inline">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                                    onclick="return confirm('Cancel this add-on?')">
                                                                <i class="bi bi-x-circle me-1"></i>Cancel
                                                            </button>
                                                        </form>
                                                    @endcan
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

            </div>

            {{-- Domain --}}
            <div class="tab-pane fade {{ $activeTab === 'domain' ? 'show active' : '' }}" id="domain" role="tabpanel" aria-labelledby="domain-tab">
                @if ($domain)
                    <div class="row">
                        <div class="col-md-6">
                            <table class="table table-sm table-borderless">
                                <tbody>
                                    <tr>
                                        <th class="w-25 text-muted">Domain</th>
                                        <td>
                                            <code>{{ $domain->name }}</code>
                                            @if ($hostingAccount->domain && $hostingAccount->domain !== $domain->name)
                                                <span class="text-muted small">(account field: {{ $hostingAccount->domain }})</span>
                                            @endif
                                        </td>
                                    </tr>
                                    <tr><th class="text-muted">Status</th><td><x-adminlte.partials.status-badge :status="$domain->status" /></td></tr>
                                    <tr><th class="text-muted">Type</th><td>{{ $domain->type ? ucfirst($domain->type) : '—' }}</td></tr>
                                    <tr><th class="text-muted">Registrar</th><td>{{ $domain->registrar ?? '—' }}</td></tr>
                                    <tr><th class="text-muted">Registration date</th><td>{{ $domain->registration_date?->format('M j, Y') ?? '—' }}</td></tr>
                                    <tr><th class="text-muted">Expiry date</th><td>{{ $domain->expiry_date?->format('M j, Y') ?? '—' }}</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <table class="table table-sm table-borderless">
                                <tbody>
                                    <tr><th class="w-25 text-muted">Next due date</th><td>{{ $domain->next_due_date?->format('M j, Y') ?? '—' }}</td></tr>
                                    <tr><th class="text-muted">Recurring amount</th><td>{{ $domain->recurring_amount !== null ? '$'.number_format((float) $domain->recurring_amount, 2) : '—' }}</td></tr>
                                    <tr><th class="text-muted">Auto renew</th><td>{{ $domain->auto_renew ? 'Yes' : 'No' }}</td></tr>
                                    <tr><th class="text-muted">Lock status</th><td>{{ $domain->lock_status ? 'Yes' : 'No' }}</td></tr>
                                    <tr><th class="text-muted">Nameservers</th><td>{{ $domain->nameservers ?? '—' }}</td></tr>
                                    <tr><th class="text-muted">Privacy enabled</th><td>{{ $domain->privacy_enabled ? 'Yes' : 'No' }}</td></tr>
                                </tbody>
                            </table>
                            <div class="d-flex gap-2">
                                <a href="http://{{ $domain->name }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-box-arrow-up-right me-1"></i> Visit website
                                </a>
                                <a href="{{ route('admin.domains.show', $domain) }}" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-gear me-1"></i> Manage domain
                                </a>
                            </div>
                        </div>
                    </div>
                @elseif ($hostingAccount->domain)
                    <x-adminlte-alert theme="warning" dismissible>
                        No domain registration record is linked to this account. Only the free-text value
                        <code>{{ $hostingAccount->domain }}</code> is stored on the account.
                    </x-adminlte-alert>
                @else
                    <p class="text-muted mb-0">No domain is associated with this product/service.</p>
                @endif

                {{-- SSL monitoring (WHMCS-style) --}}
                @if ($sslCerts->isNotEmpty())
                    <div class="mt-3 border rounded p-3">
                        <h6 class="text-muted mb-2"><i class="bi bi-shield-lock me-1"></i> SSL Certificates</h6>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr><th>Domain</th><th>Type</th><th>Status</th><th>Issued</th><th>Expires</th><th></th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($sslCerts as $cert)
                                        <tr>
                                            <td><code>{{ $cert->domain_name }}</code></td>
                                            <td>{{ $cert->certificate_type ? ucfirst(str_replace('_', ' ', $cert->certificate_type)) : '—' }}</td>
                                            <td>
                                                <x-adminlte.partials.status-badge :status="$cert->status" />
                                                @if ($cert->isExpired())
                                                    <span class="badge text-bg-danger ms-1">Expired</span>
                                                @elseif ($cert->isExpiringSoon())
                                                    <span class="badge text-bg-warning ms-1">Expiring soon</span>
                                                @endif
                                            </td>
                                            <td class="text-muted">{{ $cert->issue_date?->format('M j, Y') ?? '—' }}</td>
                                            <td class="text-muted">{{ $cert->expiry_date?->format('M j, Y') ?? '—' }}</td>
                                            <td class="text-end">
                                                <a href="{{ route('admin.ssl.show', $cert) }}" class="btn btn-sm btn-outline-secondary" title="View certificate">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </div>

            {{-- History --}}
            <div class="tab-pane fade {{ $activeTab === 'history' ? 'show active' : '' }}" id="history" role="tabpanel" aria-labelledby="history-tab">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>When</th><th>Action</th><th>Details</th><th>By</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($audit as $entry)
                                @php
                                    $decoded = json_decode((string) $entry->details, true);
                                    $details = is_array($decoded) ? $decoded : null;
                                @endphp
                                <tr>
                                    <td class="text-muted" style="white-space: nowrap;">{{ $entry->created_at?->format('M j, Y H:i') }}</td>
                                    <td><span class="badge text-bg-info">{{ $entry->action }}</span></td>
                                    <td>
                                        @if ($details)
                                            @foreach ($details as $key => $value)
                                                <span class="text-muted small">{{ $key }}:</span>
                                                <code class="small">{{ is_scalar($value) ? $value : json_encode($value) }}</code>
                                                @if (! $loop->last)<br>@endif
                                            @endforeach
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="text-muted">{{ $entry->user?->full_name ?? 'System' }}</td>
                                </tr>
                            @empty
                                <x-ui.empty-table-row colSpan="4" icon="bi bi-clock-history" title="No history recorded." />
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Notes --}}
            <div class="tab-pane fade {{ $activeTab === 'notes' ? 'show active' : '' }}" id="notes" role="tabpanel" aria-labelledby="notes-tab">
                @can('hosting.manage')
                    <form method="POST" action="{{ route('admin.hosting.notes.store', $hostingAccount) }}" class="mb-3">
                        @csrf
                        <div class="border rounded p-3 bg-body-tertiary">
                            <label for="hosting-note" class="form-label fw-semibold mb-1">Add note about this product/service</label>
                            <textarea id="hosting-note" name="note" class="form-control @error('note') is-invalid @enderror" rows="3" placeholder="Add an internal note for super-users / admins... (supports multi-line)" required>{{ old('note') }}</textarea>
                            @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="d-flex align-items-center justify-content-between mt-2">
                                <div class="form-check">
                                    <input type="checkbox" name="is_important" value="1" id="hosting-note-important" class="form-check-input" {{ old('is_important') ? 'checked' : '' }}>
                                    <label for="hosting-note-important" class="form-check-label">Mark as important</label>
                                </div>
                                <button type="submit" class="btn btn-sm btn-primary">
                                    <i class="bi bi-plus-lg me-1"></i> Add Note
                                </button>
                            </div>
                        </div>
                    </form>
                @endcan

                <div class="list-group">
                    @forelse ($notes as $note)
                        <div class="list-group-item {{ $note->is_important ? 'list-group-item-warning border-warning' : '' }}">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div class="flex-grow-1">
                                    <p class="mb-1" style="white-space: pre-wrap;">{{ $note->note }}</p>
                                    <small class="text-muted">
                                        <i class="bi bi-person me-1"></i>{{ $note->user?->full_name ?? $note->user?->email ?? 'Unknown' }}
                                        &middot; {{ $note->created_at?->format('M j, Y H:i') }} ({{ $note->created_at?->diffForHumans() }})
                                        @if ($note->is_important)
                                            <span class="badge text-bg-warning ms-1"><i class="bi bi-star-fill me-1"></i>Important</span>
                                        @endif
                                        @if ($note->created_at != $note->updated_at)
                                            <span class="text-muted ms-1">(edited {{ $note->updated_at?->diffForHumans() }})</span>
                                        @endif
                                    </small>
                                </div>
                                @can('hosting.manage')
                                    <div class="d-flex gap-1 flex-shrink-0">
                                        <button type="button" class="btn btn-sm btn-outline-primary" title="Edit note" aria-label="Edit note" data-toggle-target="edit-hosting-note-{{ $note->id }}">
                                            <i class="bi bi-pencil" aria-hidden="true"></i>
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline-danger" title="Delete note" aria-label="Delete note"
                                                data-bs-toggle="modal" data-bs-target="#delete-hosting-note-{{ $note->id }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
                                    </div>
                                @endcan
                            </div>
                            @can('hosting.manage')
                                <div class="d-none mt-3 border-top pt-3" id="edit-hosting-note-{{ $note->id }}">
                                    <form method="POST" action="{{ route('admin.hosting.notes.update', [$hostingAccount, $note]) }}">
                                        @csrf
                                        @method('PUT')
                                        <label class="visually-hidden" for="edit-hosting-note-text-{{ $note->id }}">Edit note</label>
                                        <textarea id="edit-hosting-note-text-{{ $note->id }}" name="note" class="form-control form-control-sm" rows="3" required aria-label="Edit note">{{ $note->note }}</textarea>
                                        <div class="d-flex align-items-center justify-content-between mt-2">
                                            <div class="form-check">
                                                <input type="checkbox" name="is_important" value="1" id="hosting-note-important-{{ $note->id }}" class="form-check-input" {{ $note->is_important ? 'checked' : '' }}>
                                                <label for="hosting-note-important-{{ $note->id }}" class="form-check-label">Important</label>
                                            </div>
                                            <button type="submit" class="btn btn-sm btn-primary">Save Note</button>
                                        </div>
                                    </form>
                                </div>
                            @endcan
                        </div>
                    @empty
                        <div class="text-center py-4 border rounded bg-body-tertiary">
                            <i class="bi bi-sticky text-muted" style="font-size: 1.5rem;" aria-hidden="true"></i>
                            <p class="text-muted mb-0 mt-1">No notes yet. Super-users with <code>hosting.manage</code> can add internal notes here.</p>
                        </div>
                    @endforelse
                </div>
            </div>
        </x-adminlte.partials.detail-tabs>
    </x-adminlte-card>

    @can('hosting.manage')
        @foreach ($notes as $note)
            <x-adminlte.partials.confirm-modal
                :id="'delete-hosting-note-' . $note->id"
                title="Delete note"
                message="Delete this note? This cannot be undone."
                :action="route('admin.hosting.notes.destroy', [$hostingAccount, $note])"
                confirm-label="Delete note"
            />
        @endforeach

        @if ($hostingAccount->status !== 'terminated')
            <x-adminlte.partials.confirm-modal
                id="terminate-hosting-modal"
                title="Terminate product/service"
                :message="'Terminate ' . $hostingAccount->host_name . ' (#' . $hostingAccount->id . ')? This sets the status to terminated and cannot be undone.'"
                :action="route('admin.hosting.destroy', $hostingAccount)"
                confirm-label="Terminate account"
            />
        @endif
    @endcan

    @push('js')
        <script>
            document.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-toggle-target]');
                if (!btn) return;
                var el = document.getElementById(btn.getAttribute('data-toggle-target'));
                if (el) el.classList.toggle('d-none');
            });
        </script>
    @endpush
@stop
