@extends('adminlte::page')

@section('title', 'Edit '.$hostingAccount->host_domain)

@php
    $activeTab = (string) request()->query('tab', 'details');
    if ($activeTab === 'lifecycle') {
        $activeTab = 'details';
    }
    if ($activeTab === 'ips') {
        $activeTab = 'details';
    }
    $tabs = [
        ['id' => 'details', 'label' => 'Details', 'icon' => 'bi bi-hdd-stack'],
        ['id' => 'billing', 'label' => 'Billing', 'icon' => 'bi bi-credit-card'],
    ];
@endphp

@section('content_header')
    <x-ui.page-header title="Edit {{ $hostingAccount->host_domain }}" subtitle="Update product/service configuration" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Hosting & Services', 'url' => route('admin.hosting.index')],
        ['label' => '#'.$hostingAccount->id, 'url' => route('admin.hosting.show', $hostingAccount)],
        ['label' => 'Edit', 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    <div class="row g-3">
    <div class="col-xl-9">
    <x-adminlte-card>
        <x-adminlte.partials.detail-tabs :tabs="$tabs" :active-tab="$activeTab">
            {{-- Details --}}
            <div class="tab-pane fade {{ $activeTab === 'details' ? 'show active' : '' }}" id="details" role="tabpanel" aria-labelledby="details-tab">
                {{-- Status is changed only through the guarded actions in the
                     service console (no direct dropdown — it would bypass the
                     audit trail and conflict with those actions). --}}
                <form method="POST" action="{{ route('admin.hosting.update', $hostingAccount) }}"
                      data-hosting-update-form data-original-product="{{ $hostingAccount->product_id }}">
                    @csrf
                    @method('PUT')

                    <div class="row">
                        <div class="col-md-6">
                            <x-adminlte-select name="customer_id" label="Customer" required>
                                @foreach ($customers as $customer)
                                    <option value="{{ $customer->id }}" @selected(old('customer_id', $hostingAccount->customer_id) == $customer->id)>
                                        {{ $customer->full_name }} — {{ $customer->user?->email ?? $customer->display_id }}
                                    </option>
                                @endforeach
                            </x-adminlte-select>
                        </div>
                        <div class="col-md-6">
                            <x-adminlte-select name="product_id" label="Package (product)" required>
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}" data-module="{{ $product->provisioning_module }}" @selected(old('product_id', $hostingAccount->product_id) == $product->id)>
                                        {{ $product->name }} — {{ number_format($product->price, 2) }}
                                    </option>
                                @endforeach
                            </x-adminlte-select>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <x-adminlte-input name="host_domain" label="Host/Domain" placeholder="e.g. example.com"
                                              value="{{ old('host_domain', $hostingAccount->host_domain) }}" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <x-adminlte-select name="server_id" label="Server (optional)">
                                <option value="">— Unassigned —</option>
                                @foreach ($servers as $server)
                                    <option value="{{ $server->id }}" data-server-type="{{ $server->server_type }}" @selected(old('server_id', $hostingAccount->server_id) == $server->id)>
                                        {{ $server->name }} ({{ $server->ip_address }})
                                    </option>
                                @endforeach
                            </x-adminlte-select>
                        </div>
                        @include('admin.hosting.partials._server-type-warning')
                    </div>
                    {{-- username / username_prefix are legacy/module-managed — credentials live in modules --}}

                    <x-adminlte-textarea name="notes" label="Admin notes (internal only)" rows="3"
                                         placeholder="Internal notes — never shown to the customer">{{ old('notes', $hostingAccount->notes) }}</x-adminlte-textarea>

                    <div class="d-flex gap-2 mt-2">
                        <a href="{{ route('admin.hosting.show', $hostingAccount) }}" class="btn btn-outline-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Update Hosting Service
                        </button>
                    </div>
                </form>

                {{-- IP assignment — the retired IP Addresses tab now lives here --}}
                <div class="mt-3 pt-3 border-top">
                    <h6 class="mb-2">IP assignment</h6>
                    <x-adminlte.partials.ip-assignment-modal id="hosting-ip-assignment" ownerType="hosting_account" :ownerId="$hostingAccount->id" mode="assign" :allowPull="true" triggerLabel="Assign IPs" :subnets="$ipSubnets" :vlans="$vlans ?? []" />

                    <div class="mt-3">
                        <h6 class="mb-2">Assigned IPs</h6>
                        @if ($assignedIps->isNotEmpty())
                            <form method="POST" action="{{ route('admin.hosting.release-ip', $hostingAccount) }}">
                                @csrf
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width: 2rem;">
                                                    <input type="checkbox" class="form-check-input" id="select-all-leases" title="Select all" aria-label="Select all leases">
                                                </th>
                                                <th>IP address</th>
                                                <th>Type</th>
                                                <th>Subnet</th>
                                                <th>PTR record</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($assignedIps as $ip)
                                                <tr>
                                                    <td><input type="checkbox" name="ip_address_ids[]" value="{{ $ip->id }}" class="form-check-input lease-check" aria-label="Select {{ $ip->ip_address }}"></td>
                                                    <td><code>{{ $ip->ip_address }}</code></td>
                                                    <td>{{ $ip->type ? ucfirst(str_replace('_', ' ', $ip->type)) : '—' }}</td>
                                                    <td>{{ $ip->subnet?->name ?? '—' }}</td>
                                                    <td class="text-muted">{{ $ip->ptr_record ?? '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div class="d-flex gap-2 mt-2">
                                    <input type="text" name="reason" class="form-control form-control-sm"
                                           placeholder="Release reason (optional)" maxlength="1000" aria-label="Release reason">
                                    <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap" id="release-selected-btn" disabled>
                                        <i class="bi bi-arrow-counterclockwise me-1"></i> Release selected
                                    </button>
                                </div>
                            </form>
                        @else
                            <p class="text-muted mb-0">No IP assigned</p>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Billing --}}
            <div class="tab-pane fade {{ $activeTab === 'billing' ? 'show active' : '' }}" id="billing" role="tabpanel" aria-labelledby="billing-tab">
                <form method="POST" action="{{ route('admin.hosting.update-billing', $hostingAccount) }}">
                    @csrf
                    @method('PUT')

                    <h6 class="text-muted"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i> Renewal schedule</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <x-adminlte-select name="billing_cycle" label="Billing cycle">
                                @foreach (\App\Models\Order::BILLING_CYCLES as $cycle)
                                    <option value="{{ $cycle }}" @selected(old('billing_cycle', $order?->billing_cycle ?? $hostingAccount->product?->billing_cycle) === $cycle)>
                                        {{ ucfirst(str_replace('_', ' ', $cycle)) }}
                                    </option>
                                @endforeach
                            </x-adminlte-select>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="next_billing_date" class="form-label">Next renewal date</label>
                                <input type="date" name="next_billing_date" id="next_billing_date"
                                       value="{{ old('next_billing_date', $billingItem?->next_billing_date?->format('Y-m-d')) }}"
                                       class="form-control @error('next_billing_date') is-invalid @enderror"
                                       aria-describedby="next-billing-help next-billing-context next-billing-risk{{ $errors->has('next_billing_date') ? ' next-billing-error' : '' }}"
                                       data-next-invoice-date="{{ $billingItem?->next_invoice_date?->format('Y-m-d') }}"
                                       data-last-billing-date="{{ $order?->last_billing_date?->format('Y-m-d') }}">
                                <div id="next-billing-help" class="form-text">This service's renewal date. Saving it sets both the billing and invoice pointers for this service.</div>
                                <div id="next-billing-context" class="form-text">
                                    Next invoice date: {{ $billingItem?->next_invoice_date?->format('M j, Y') ?? 'not set' }}
                                </div>
                                @if ($hostingAccount->next_due_date)
                                    <div class="form-text text-muted">Account due date: {{ $hostingAccount->next_due_date->format('M j, Y') }} (overrides the renewal date for overdue checks).</div>
                                @endif
                                <div id="next-billing-risk" class="form-text text-warning d-none" role="status" aria-live="polite"></div>
                                @error('next_billing_date') <div id="next-billing-error" class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>
                        </div>
                    </div>

                    <h6 class="text-muted"><i class="bi bi-credit-card me-1" aria-hidden="true"></i> Payment &amp; amount</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <x-adminlte-select name="payment_method" label="Payment method">
                                <option value="">— None —</option>
                                @foreach ($paymentMethods as $value => $label)
                                    <option value="{{ $value }}" @selected(old('payment_method', $order?->payment_method) === $value)>{{ $label }}</option>
                                @endforeach
                            </x-adminlte-select>
                        </div>
                        <div class="col-md-6">
                            <x-adminlte-input name="subscription_id" label="Subscription ID" placeholder="Optional gateway subscription reference"
                                              value="{{ old('subscription_id', $order?->subscription_id) }}" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Recurring amount</label>
                                <div class="form-control-plaintext py-2">
                                    {{ $recurringAmount !== null ? '$'.number_format($recurringAmount, 2) : '—' }}
                                </div>
                            </div>
                        </div>
                    </div>

                    @if (! $order)
                        <x-adminlte-alert theme="warning" dismissible>
                            This product/service has no linked order — order-level billing fields apply only once an order exists.
                        </x-adminlte-alert>
                    @endif

                    <div class="d-flex gap-2 mt-2">
                        <a href="{{ route('admin.hosting.show', $hostingAccount) }}" class="btn btn-outline-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Update Billing Info
                        </button>
                    </div>
                </form>
            </div>

        </x-adminlte.partials.detail-tabs>
    </x-adminlte-card>
    </div>
    <div class="col-xl-3">
        <x-adminlte-card class="mh-service-console sticky-top" style="top: 1rem;" title="Service console">
            {{-- Lifecycle console: controls moved out of the tab --}}
            @include('admin.hosting.partials._service-controls', ['controls' => $controls])
        </x-adminlte-card>
    </div>
    </div>

    @push('js')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                // Select-all for the release-leases checkboxes on the IP tab.
                var selectAll = document.getElementById('select-all-leases');
                var checkboxes = document.querySelectorAll('.lease-check');
                var releaseBtn = document.getElementById('release-selected-btn');
                if (selectAll && releaseBtn && checkboxes.length > 0) {
                    function update() {
                        var any = Array.prototype.some.call(checkboxes, function (cb) { return cb.checked; });
                        releaseBtn.disabled = !any;
                        selectAll.checked = Array.prototype.every.call(checkboxes, function (cb) { return cb.checked; });
                    }
                    checkboxes.forEach(function (cb) { cb.addEventListener('change', update); });
                    selectAll.addEventListener('change', function () {
                        checkboxes.forEach(function (cb) { cb.checked = selectAll.checked; });
                        update();
                    });
                    update();
                }

                // Keep the active pane open across the back() redirects the
                // lifecycle / IP / billing actions return with. Skipped
                // when the Details form failed validation — its error fields
                // live on the Details pane (and we let the Billing tab's own
                // validation errors surface on the Billing pane instead).
                @if ($errors->hasAny(['customer_id', 'product_id', 'server_id', 'host_domain', 'notes']))
                var detailsTab = document.querySelector('[data-bs-target="#details"]');
                if (detailsTab) detailsTab.click();
                @else
                var stored = null;
                try { stored = sessionStorage.getItem('hosting-edit-active-tab'); } catch (e) {}
                if (stored && stored !== 'lifecycle' && stored !== 'ips') {
                    var restoreTab = document.querySelector('[data-bs-target="#' + stored + '"]');
                    if (restoreTab) restoreTab.click();
                }
                @endif

                document.querySelectorAll('[data-bs-toggle="tab"]').forEach(function (tab) {
                    tab.addEventListener('shown.bs.tab', function () {
                        var id = (tab.getAttribute('data-bs-target') || '').replace('#', '');
                        if (id) {
                            try { sessionStorage.setItem('hosting-edit-active-tab', id); } catch (e) {}
                        }
                    });
                });

                // A product change here is not propagated to the order item or
                // the remote panel, so make it an explicit decision.
                var updateForm = document.querySelector('[data-hosting-update-form]');
                if (updateForm) {
                    updateForm.addEventListener('submit', function (event) {
                        var select = updateForm.querySelector('select[name="product_id"]');
                        var original = updateForm.getAttribute('data-original-product');
                        if (!select || original === null || select.value === original) return;
                        if (!window.confirm('Change the package for this service? The order item and the remote panel package are not updated by this form.')) {
                            event.preventDefault();
                        }
                    });
                }

                var nextBilling = document.getElementById('next_billing_date');
                var nextBillingRisk = document.getElementById('next-billing-risk');

                function formatIsoDate(iso) {
                    var parts = iso.split('-');
                    return new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10))
                        .toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
                }

                function updateNextBillingRisk() {
                    if (!nextBilling || !nextBillingRisk) return;
                    var value = nextBilling.value;
                    var invoiceDate = nextBilling.getAttribute('data-next-invoice-date') || '';
                    var lastBillingDate = nextBilling.getAttribute('data-last-billing-date') || '';
                    var notes = [];
                    if (value && invoiceDate && value < invoiceDate) {
                        notes.push('This date is before the next invoice date (' + formatIsoDate(invoiceDate) + '). The billing engine may generate an invoice for a period that is already billed unless an open invoice blocks it.');
                    }
                    if (value && lastBillingDate && value < lastBillingDate) {
                        notes.push('This date is before the last billing date (' + formatIsoDate(lastBillingDate) + '), so a period the customer already paid for may be billed again.');
                    }
                    nextBillingRisk.textContent = notes.join(' ');
                    nextBillingRisk.classList.toggle('d-none', notes.length === 0);
                }

                if (nextBilling && nextBillingRisk) {
                    nextBilling.addEventListener('input', updateNextBillingRisk);
                    updateNextBillingRisk();
                }
            });
        </script>
    @endpush
@stop
