@extends('adminlte::page')

@section('title', 'Add Product')

@php
    // After a validation error the tab holding the problem stays open.
    $activeTab = 'details';
    if ($errors->any()) {
        $errorKeys = collect($errors->keys());
        if ($errorKeys->contains(fn ($key) => str_starts_with((string) $key, 'option_links') || str_starts_with((string) $key, 'option_groups'))) {
            $activeTab = 'options';
        } elseif ($errorKeys->contains(fn ($key) => str_starts_with((string) $key, 'pricing') || in_array((string) $key, [
            'payment_type', 'quantity_behaviour', 'recurring_cycles_limit', 'auto_terminate_value', 'auto_terminate_unit',
            'prorata_enabled', 'prorata_date', 'prorata_charge_next_month',
        ], true))) {
            $activeTab = 'pricing';
        }
    }
@endphp

@section('content_header')
    <x-ui.page-header title="Add Product" subtitle="Create a new product with billing and provisioning options" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Products', 'url' => route('admin.products.index')],
        ['label' => 'Add Product', 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    <x-adminlte.partials.form-card
        icon="bi bi-box"
        title="New Product"
        :action="route('admin.products.store')"
        form-id="product-create-form"
        :show-footer="false"
    >
        {{-- Save / Cancel live in the card header (card-tools), matching the
             edit page. Save submits the form by id; Cancel returns to the
             products list. --}}
        <x-slot name="tools">
            <a href="{{ route('admin.products.index') }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Cancel
            </a>
            <button type="submit" form="product-create-form" class="btn btn-sm btn-primary">
                <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Save Product
            </button>
        </x-slot>

        {{-- Tab navigation (single form, one save) --}}
        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'details' ? 'active' : '' }}" id="create-tab-details"
                        data-bs-toggle="tab" data-bs-target="#create-pane-details" type="button" role="tab"
                        aria-controls="create-pane-details" aria-selected="{{ $activeTab === 'details' ? 'true' : 'false' }}">
                    <i class="bi bi-info-circle me-1"></i> Details
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'pricing' ? 'active' : '' }}" id="create-tab-pricing"
                        data-bs-toggle="tab" data-bs-target="#create-pane-pricing" type="button" role="tab"
                        aria-controls="create-pane-pricing" aria-selected="{{ $activeTab === 'pricing' ? 'true' : 'false' }}">
                    <i class="bi bi-currency-rupee me-1"></i> Pricing
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'options' ? 'active' : '' }}" id="create-tab-options"
                        data-bs-toggle="tab" data-bs-target="#create-pane-options" type="button" role="tab"
                        aria-controls="create-pane-options" aria-selected="{{ $activeTab === 'options' ? 'true' : 'false' }}">
                    <i class="bi bi-sliders me-1"></i> Options
                </button>
            </li>
        </ul>

        <div class="tab-content">
            {{-- Details --}}
            <div class="tab-pane fade {{ $activeTab === 'details' ? 'show active' : '' }}" id="create-pane-details"
                 role="tabpanel" aria-labelledby="create-tab-details">
                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-input name="name" label="Name" placeholder="e.g. Business cPanel Hosting"
                                          value="{{ old('name') }}" required />
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-select name="product_group_id" label="Product group">
                            <option value="">— None —</option>
                            @foreach ($groups as $group)
                                <option value="{{ $group->id }}" @selected((string) old('product_group_id') === (string) $group->id)>{{ $group->name }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-select name="billing_cycle" label="Default billing cycle" required>
                            @foreach ($defaultCycles as $value => $label)
                                <option value="{{ $value }}" @selected(old('billing_cycle', 'monthly') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-select name="provisioning_module" label="Provisioning module" required>
                            @foreach ($provisioningModules as $value => $label)
                                <option value="{{ $value }}" @selected(old('provisioning_module', 'manual') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-adminlte-select>
                        <div class="form-text">Auto provisions when the order is paid; Manual never touches the host — you build the account/VM from the service page, with the product's template selection.</div>
                        <x-adminlte-select name="product_type" label="Product type" required>
                            @foreach ($productTypes as $value => $label)
                                <option value="{{ $value }}" @selected(old('product_type', 'shared_hosting') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-select name="server_group_id" label="Server group">
                            <option value="">— None —</option>
                            @foreach ($serverGroups as $serverGroup)
                                <option value="{{ $serverGroup->id }}" data-allowed-type="{{ $serverGroup->allowed_server_type }}" @selected((string) old('server_group_id') === (string) $serverGroup->id)>{{ $serverGroup->name }}</option>
                            @endforeach
                        </x-adminlte-select>
                        <div class="form-text">Only groups matching the selected module are listed; a group with no server of that type will fail provisioning.</div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-select name="welcome_email_template_id" label="Welcome email template">
                            <option value="">— None —</option>
                            @foreach ($emailTemplates as $template)
                                <option value="{{ $template->id }}" @selected((string) old('welcome_email_template_id') === (string) $template->id)>{{ $template->name }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-select name="status" label="Status">
                            <option value="active" @selected(old('status', 'active') === 'active')>Active</option>
                            <option value="inactive" @selected(old('status') === 'inactive')>Inactive</option>
                        </x-adminlte-select>
                    </div>
                </div>

                <x-adminlte-input name="sort_order" type="number" min="0" label="Sort order"
                                  value="{{ old('sort_order', 0) }}" />

                <x-adminlte-textarea name="description" label="Description" rows="2"
                                     placeholder="Optional product description">{{ old('description') }}</x-adminlte-textarea>

                {{-- Each flag posts a hidden 0 ahead of the checkbox, so an
                     unchecked box submits "0" instead of nothing — otherwise
                     old() falls back to the default and silently re-checks the
                     box after a validation error. Only show_in_order is on by
                     default; only_admin in particular must not be. --}}
                <div class="row">
                    @foreach ([
                        'require_domain' => ['Requires a domain', false],
                        'show_in_order' => ['Visible in order form', true],
                        'show_in_affiliate' => ['Visible to affiliates', false],
                        'only_admin' => ['Admin-only ordering', false],
                        'require_public_ip' => ['Requires a public IP', false],
                        'require_private_ip' => ['Requires a private IP', false],
                        'is_bundle' => ['This is a bundle', false],
                    ] as $field => [$label, $default])
                        <div class="col-md-3">
                            <div class="form-check">
                                <input type="hidden" name="{{ $field }}" value="0">
                                <input class="form-check-input" type="checkbox" name="{{ $field }}" value="1"
                                       id="{{ $field }}"
                                       @checked(filter_var(old($field, $default), FILTER_VALIDATE_BOOLEAN))>
                                <label class="form-check-label" for="{{ $field }}">{{ $label }}</label>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Pricing --}}
            <div class="tab-pane fade {{ $activeTab === 'pricing' ? 'show active' : '' }}" id="create-pane-pricing"
                 role="tabpanel" aria-labelledby="create-tab-pricing">
                @include('admin.products._pricing')
            </div>

            {{-- Options --}}
            <div class="tab-pane fade {{ $activeTab === 'options' ? 'show active' : '' }}" id="create-pane-options"
                 role="tabpanel" aria-labelledby="create-tab-options">
                @include('admin.products._options_create')
            </div>
        </div>
    </x-adminlte.partials.form-card>

    @push('js')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var moduleSelect = document.querySelector('select[name="provisioning_module"]');
                var typeSelect = document.querySelector('select[name="product_type"]');
                if (!moduleSelect || !typeSelect) return;

                var typesByModule = @json($productTypesByModule);
                var labels = @json($productTypes);

                var syncProductTypes = function () {
                    var slug = String(moduleSelect.value || '').split('|')[0];
                    var allowed = typesByModule[slug] || [];
                    var values = allowed.length ? allowed : Object.keys(labels);
                    var current = typeSelect.value;

                    typeSelect.innerHTML = '';
                    values.forEach(function (value) {
                        var option = document.createElement('option');
                        option.value = value;
                        option.textContent = labels[value] || value;
                        typeSelect.appendChild(option);
                    });
                    if (values.indexOf(current) !== -1) typeSelect.value = current;
                };

                moduleSelect.addEventListener('change', syncProductTypes);
                syncProductTypes();

                // Server groups follow the module: a typed group is only valid
                // for its own server type (manual/custom need an Any group).
                var groupSelect = document.querySelector('select[name="server_group_id"]');

                var syncServerGroups = function () {
                    if (!groupSelect) return;

                    var slug = String(moduleSelect.value || '').split('|')[0].toLowerCase();

                    Array.prototype.forEach.call(groupSelect.options, function (option) {
                        var allowed = String(option.getAttribute('data-allowed-type') || '').toLowerCase();
                        var incompatible = allowed !== '' && allowed !== slug;
                        option.hidden = incompatible;
                        option.disabled = incompatible;
                    });

                    if (groupSelect.selectedOptions[0] && groupSelect.selectedOptions[0].disabled) {
                        groupSelect.value = '';
                    }
                };

                moduleSelect.addEventListener('change', syncServerGroups);
                syncServerGroups();
            });
        </script>
    @endpush
@stop
