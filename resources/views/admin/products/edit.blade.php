@extends('adminlte::page')

@section('title', 'Edit '.$product->name)

@php
    // Enable the SortableJS plugin so @pluginScripts injects it for the
    // option-link drag-to-reorder on the Options tab.
    app(\ColorlibHQ\AdminLte\Plugins\PluginManager::class)->enable('sortablejs');

    // After a validation error the tab holding the problem stays open. After a
    // successful save the update redirects back here, so the flashed tab
    // (the one the user was editing) is restored too.
    $activeTab = session('active_tab', 'details');
    if ($errors->any()) {
        $errorKeys = collect($errors->keys());
        if ($errorKeys->contains(fn ($key) => str_starts_with((string) $key, 'option_links') || str_starts_with((string) $key, 'option_groups'))) {
            $activeTab = 'options';
        } elseif ($errorKeys->contains(fn ($key) => str_starts_with((string) $key, 'pricing') || in_array((string) $key, [
            'payment_type', 'quantity_behaviour', 'recurring_cycles_limit', 'auto_terminate_value', 'auto_terminate_unit',
            'prorata_enabled', 'prorata_date', 'prorata_charge_next_month',
        ], true))) {
            $activeTab = 'pricing';
        } elseif ($errorKeys->contains(fn ($key) => str_starts_with((string) $key, 'config.'))) {
            $activeTab = 'modules';
        }
    }

    // The Modules tab lists plugin modules only (the provisioning builtins are
    // configured on the Details tab), so count only the links it displays.
    $enabledModuleCount = collect($linkableModules ?? [])->filter(
        fn ($mod) => (bool) ($product->moduleLinks->firstWhere('module_slug', $mod['slug'])?->enabled)
    )->count();
@endphp

@section('content_header')
    <x-ui.page-header :title="'Edit ' . $product->name" subtitle="Update product details, pricing and configuration" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Products', 'url' => route('admin.products.index')],
        ['label' => $product->name, 'url' => route('admin.products.show', $product)],
        ['label' => 'Edit', 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />
    @php $missingRequiredOptionKeys = $missingRequiredOptionKeys ?? []; @endphp
    @if (! empty($missingRequiredOptionKeys))
        <x-adminlte-alert theme="warning" dismissible>
            <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
            @include('admin.products.partials._missing-option-warning')
        </x-adminlte-alert>
    @endif

    <x-adminlte.partials.form-card
        icon="bi bi-pencil-square"
        title="Edit Product"
        :action="route('admin.products.update', $product)"
        method="PUT"
        form-id="product-edit-form"
        :show-footer="false"
    >
        {{-- Save / Cancel live in the card header (card-tools), attached to
             the Edit Product container. Save submits the form by id; Cancel
             returns to the product's show page. --}}
        <x-slot name="tools">
            <a href="{{ route('admin.products.show', $product) }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Cancel
            </a>
            <button type="submit" form="product-edit-form" class="btn btn-sm btn-primary">
                <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Save Changes
            </button>
        </x-slot>

        <input type="hidden" name="active_tab" id="active-tab-input" value="{{ $activeTab }}">

        {{-- Tab navigation (single form, one save) --}}
        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'details' ? 'active' : '' }}" id="edit-tab-details"
                        data-bs-toggle="tab" data-bs-target="#edit-pane-details" type="button" role="tab"
                        aria-controls="edit-pane-details" aria-selected="{{ $activeTab === 'details' ? 'true' : 'false' }}">
                    <i class="bi bi-info-circle me-1"></i> Details
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'pricing' ? 'active' : '' }}" id="edit-tab-pricing"
                        data-bs-toggle="tab" data-bs-target="#edit-pane-pricing" type="button" role="tab"
                        aria-controls="edit-pane-pricing" aria-selected="{{ $activeTab === 'pricing' ? 'true' : 'false' }}">
                    <i class="bi bi-currency-rupee me-1"></i> Pricing
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'options' ? 'active' : '' }}" id="edit-tab-options"
                        data-bs-toggle="tab" data-bs-target="#edit-pane-options" type="button" role="tab"
                        aria-controls="edit-pane-options" aria-selected="{{ $activeTab === 'options' ? 'true' : 'false' }}">
                    <i class="bi bi-sliders me-1"></i> Options
                    @if (! empty($missingRequiredOptionKeys))
                        <span class="badge text-bg-warning ms-1" title="Missing required: {{ implode(', ', \App\Services\Provisioning\ModuleRequiredOptions::labelledKeys($missingRequiredOptionKeys)) }}">{{ count($missingRequiredOptionKeys) }} missing</span>
                    @else
                        @if (($product->optionLinks->count() ?? 0) > 0)
                            <span class="badge text-bg-secondary ms-1">{{ $product->optionLinks->count() }}</span>
                        @endif
                    @endif
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'modules' ? 'active' : '' }}" id="edit-tab-modules"
                        data-bs-toggle="tab" data-bs-target="#edit-pane-modules" type="button" role="tab"
                        aria-controls="edit-pane-modules" aria-selected="{{ $activeTab === 'modules' ? 'true' : 'false' }}">
                    <i class="bi bi-puzzle me-1"></i> Modules
                    @if ($enabledModuleCount > 0)
                        <span class="badge text-bg-info ms-1">{{ $enabledModuleCount }}</span>
                    @endif
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $activeTab === 'upgrade-paths' ? 'active' : '' }}" id="edit-tab-upgrade-paths"
                        data-bs-toggle="tab" data-bs-target="#edit-pane-upgrade-paths" type="button" role="tab"
                        aria-controls="edit-pane-upgrade-paths" aria-selected="{{ $activeTab === 'upgrade-paths' ? 'true' : 'false' }}">
                    <i class="bi bi-arrow-repeat me-1"></i> Upgrade Paths
                    @if (($upgradePaths->count() ?? 0) > 0)
                        <span class="badge text-bg-secondary ms-1">{{ $upgradePaths->count() }}</span>
                    @endif
                </button>
            </li>
        </ul>

        <div class="tab-content">
            {{-- Details --}}
            <div class="tab-pane fade {{ $activeTab === 'details' ? 'show active' : '' }}" id="edit-pane-details"
                 role="tabpanel" aria-labelledby="edit-tab-details">
                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-input name="name" label="Name" placeholder="e.g. Business cPanel Hosting"
                                          value="{{ old('name', $product->name) }}" required />
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-select name="product_group_id" label="Product group">
                            <option value="">— None —</option>
                            @foreach ($groups as $group)
                                <option value="{{ $group->id }}" @selected((string) old('product_group_id', $product->product_group_id) === (string) $group->id)>{{ $group->name }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-select name="billing_cycle" label="Default billing cycle" required>
                            @foreach ($defaultCycles as $value => $label)
                                <option value="{{ $value }}" @selected(old('billing_cycle', $product->billing_cycle) === $value)>{{ $label }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-select name="provisioning_module" label="Provisioning module" required>
                            @foreach ($provisioningModules as $value => $label)
                                <option value="{{ $value }}" @selected(old('provisioning_module', $product->provisioningSelection()) === $value)>{{ $label }}</option>
                            @endforeach
                        </x-adminlte-select>
                        <div class="form-text">Auto provisions when the order is paid; Manual never touches the host — you build the account/VM from the service page, with the product's template selection.</div>
                        <x-adminlte-select name="product_type" label="Product type" required>
                            @foreach ($productTypes as $value => $label)
                                <option value="{{ $value }}" @selected(old('product_type', $product->product_type ?: 'shared_hosting') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-select name="server_group_id" label="Server group">
                            <option value="">— None —</option>
                            @foreach ($serverGroups as $serverGroup)
                                <option value="{{ $serverGroup->id }}" data-allowed-type="{{ $serverGroup->allowed_server_type }}" @selected((string) old('server_group_id', $product->server_group_id) === (string) $serverGroup->id)>{{ $serverGroup->name }}</option>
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
                                <option value="{{ $template->id }}" @selected((string) old('welcome_email_template_id', $product->welcome_email_template_id) === (string) $template->id)>{{ $template->name }}</option>
                            @endforeach
                        </x-adminlte-select>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-select name="status" label="Status">
                            <option value="active" @selected(old('status', $product->status) === 'active')>Active</option>
                            <option value="inactive" @selected(old('status', $product->status) === 'inactive')>Inactive</option>
                        </x-adminlte-select>
                    </div>
                </div>

                <x-adminlte-input name="sort_order" type="number" min="0" label="Sort order"
                                  value="{{ old('sort_order', $product->sort_order) }}" />

                <x-adminlte-textarea name="description" label="Description" rows="2"
                                     placeholder="Optional product description">{{ old('description', $product->description) }}</x-adminlte-textarea>

                {{-- Each flag posts a hidden 0 ahead of the checkbox, so an
                     unchecked box submits "0" instead of nothing — otherwise
                     old() falls back to the stored value and silently
                     re-checks the box after a validation error. --}}
                <div class="row">
                    @foreach ([
                        'require_domain' => 'Requires a domain',
                        'show_in_order' => 'Visible in order form',
                        'show_in_affiliate' => 'Visible to affiliates',
                        'only_admin' => 'Admin-only ordering',
                        'require_public_ip' => 'Requires a public IP',
                        'require_private_ip' => 'Requires a private IP',
                        'is_bundle' => 'This is a bundle',
                    ] as $field => $label)
                        <div class="col-md-3">
                            <div class="form-check">
                                <input type="hidden" name="{{ $field }}" value="0">
                                <input class="form-check-input" type="checkbox" name="{{ $field }}" value="1"
                                       id="{{ $field }}"
                                       @checked(filter_var(old($field, $product->{$field}), FILTER_VALIDATE_BOOLEAN))>
                                <label class="form-check-label" for="{{ $field }}">{{ $label }}</label>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Pricing --}}
            <div class="tab-pane fade {{ $activeTab === 'pricing' ? 'show active' : '' }}" id="edit-pane-pricing"
                 role="tabpanel" aria-labelledby="edit-tab-pricing">
                @include('admin.products._pricing')
            </div>

            {{-- Options --}}
            <div class="tab-pane fade {{ $activeTab === 'options' ? 'show active' : '' }}" id="edit-pane-options"
                 role="tabpanel" aria-labelledby="edit-tab-options">
                {{-- Attach picker: a JS-fetch action (not a nested form), so it can
                     live inside the update form. Reloads after attaching. --}}
                <div class="d-flex flex-wrap gap-2 align-items-end mb-3 border rounded p-2">
                    <div class="flex-grow-1" style="min-width: 220px;">
                        <label class="form-label small text-muted mb-1" for="option-group-select">Attach an option group</label>
                        <select id="option-group-select" class="form-select form-select-sm">
                            <option value="">— Select option group —</option>
                            @foreach ($availableGroups as $group)
                                <option value="{{ $group->id }}">{{ $group->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" value="1" id="new-link-customer-editable">
                        <label class="form-check-label" for="new-link-customer-editable">Customer editable</label>
                    </div>
                    <button type="button" id="option-attach-btn" class="btn btn-sm btn-primary mb-1">
                        <i class="bi bi-link-45deg me-1"></i> Attach
                    </button>
                </div>

                @include('admin.products._options')
            </div>

            {{-- Modules --}}
            <div class="tab-pane fade {{ $activeTab === 'modules' ? 'show active' : '' }}" id="edit-pane-modules"
                 role="tabpanel" aria-labelledby="edit-tab-modules">
                {{-- Enable/disable + per-product config for active plugin modules
                     (provisioning builtins are configured on the Details tab
                     via provisioning module + server group). Lives inside the
                     single update form, so actions run via fetch (no nested
                     forms) — same pattern as the option attach picker. --}}
                @php $linkableModules = $linkableModules ?? []; $builtinLinks = $builtinLinks ?? []; $registry = $registry ?? app(\App\Services\Integrations\IntegrationRegistry::class); @endphp
                @forelse ($linkableModules as $mod)
                    @php
                        $slug = $mod['slug'];
                        $link = $product->moduleLinks->firstWhere('module_slug', $slug);
                        $schema = [];
                        $cfg = $link?->config ?? [];
                        try { $schema = $registry->configSchemaFor($slug); } catch (\Throwable $e) { $schema = ['fields' => []]; }
                        try { $cfg = $registry->decryptConfigFor($slug, $cfg); } catch (\Throwable $e) {}
                        $isBuiltin = (bool) ($mod['builtin'] ?? false);
                    @endphp
                    <div class="border rounded p-3 mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div>
                                <strong>{{ $mod['name'] }}</strong>
                                <span class="text-muted small ms-1">{{ $slug }}</span>
                                @if($isBuiltin)<span class="badge text-bg-light border ms-1">builtin</span>@endif
                                <span class="badge text-bg-secondary ms-1">{{ $mod['group'] }}</span>
                                @if ($link?->enabled) <span class="badge text-bg-success ms-1">Enabled</span> @endif
                            </div>
                            <button type="button"
                                    class="btn btn-sm {{ $link?->enabled ? 'btn-outline-warning' : 'btn-outline-success' }}"
                                    data-module-toggle
                                    data-url="{{ route('admin.products.modules.toggle', [$product, $slug]) }}">
                                {{ $link?->enabled ? 'Disable' : 'Enable' }}
                            </button>
                        </div>
                        @if ($link?->enabled && ! empty($schema['fields']))
                            <div class="module-config-fields">
                                @include('admin.products._module_config_fields', ['schema' => $schema, 'cfg' => $cfg])
                            </div>
                            <button type="button" class="btn btn-sm btn-primary mt-3 module-config-save"
                                    data-url="{{ route('admin.products.modules.config', [$product, $slug]) }}">
                                <i class="bi bi-save me-1"></i>Save {{ $mod['name'] }} config
                            </button>
                        @elseif ($link?->enabled)
                            <p class="text-muted small mb-0 mt-2">This module has no per-product configuration.</p>
                        @endif
                    </div>
                @empty
                    <p class="text-muted mb-0">No modules available.</p>
                @endforelse

                {{-- Leftover builtin links: the Details tab is the single
                     selector, so this is read-only. A non-primary link that is
                     still enabled keeps its required option keys until the next
                     save (ProvisioningModuleLinker disables it then). --}}
                @php $leftoverLinks = array_values(array_filter($builtinLinks, fn (array $link): bool => $link['enabled'] && ! $link['isPrimary'])); @endphp
                @if (! empty($leftoverLinks))
                    <div class="alert alert-warning py-2 mb-3" role="status">
                        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                        The Details tab is the single module selector, but
                        @foreach ($leftoverLinks as $link)
                            <strong>{{ $link['name'] }}</strong> ({{ $link['slug'] }}){{ $loop->last ? '' : ', ' }}
                        @endforeach
                        is still enabled from an earlier selection. Saving this product disables it and releases its required option keys.
                    </div>
                @endif

                {{-- SSL provider configuration (builtin service module, no server).
                     Shown only while SSL is the Details-tab selection; the link
                     itself is created and enabled by that selection, so this
                     card carries configuration only. --}}
                @php
                    $sslLink = $product->moduleLinks->firstWhere('module_slug', 'ssl');
                    $sslSchema = ['fields' => []];
                    try { $sslSchema = $registry->configSchemaFor('ssl'); } catch (\Throwable $e) {}
                    $sslCfg = [];
                    if ($sslLink !== null) {
                        try { $sslCfg = $registry->decryptConfigFor('ssl', is_array($sslLink->config) ? $sslLink->config : []); } catch (\Throwable $e) {}
                    }
                @endphp
                @if (trim((string) $product->provisioning_module) === 'ssl')
                    <div class="border rounded p-3 mb-3">
                        <strong>SSL certificate provider</strong>
                        <span class="text-muted small ms-1">ssl</span>
                        <span class="badge text-bg-light border ms-1">builtin</span>
                        <p class="text-muted small mb-2 mt-1">
                            No server is required for SSL products. Until a provider and its API credentials
                            are set, provisioning fails closed and the service stays pending.
                            At issue time the module also reads the order option keys
                            <code>certificate_type</code>, <code>csr</code>, <code>san</code> and
                            <code>approver_email</code> when the product defines them.
                        </p>
                        @if ($sslLink?->enabled && ! empty($sslSchema['fields']))
                            <div class="module-config-fields">
                                @include('admin.products._module_config_fields', ['schema' => $sslSchema, 'cfg' => $sslCfg])
                            </div>
                            <button type="button" class="btn btn-sm btn-primary mt-3 module-config-save"
                                    data-url="{{ route('admin.products.modules.config', [$product, 'ssl']) }}">
                                <i class="bi bi-save me-1"></i>Save SSL config
                            </button>
                        @else
                            <p class="text-muted small mb-0">
                                Save this product once with SSL Certificate Provisioning selected, then configure the provider here.
                            </p>
                        @endif
                    </div>
                @endif

                {{-- Template restrictions (this product) — shared card, one per module.
                     Each has its own merge-save endpoint; the JS below wires every
                     card generically via the data-prefix hook. --}}
                @php
                    $hypervUnionOptions = $hypervUnionOptions ?? [];
                    $hypervAllowedTemplates = $hypervAllowedTemplates ?? [];
                    $hypervIsHypervProduct = $hypervIsHypervProduct ?? false;
                    $hypervHasLink = $hypervHasLink ?? false;
                @endphp
                @if ($hypervIsHypervProduct)
                    @include('admin.products.partials._template-restriction', [
                        'prefix' => 'hyperv',
                        'title' => 'Hyper-V templates (this product)',
                        'options' => array_map(
                            static fn (array $o): array => ['value' => (string) $o['name'], 'label' => (string) $o['label'], 'meta' => null],
                            $hypervUnionOptions,
                        ),
                        'allowed' => $hypervAllowedTemplates,
                        'saveUrl' => route('admin.products.modules.templates', [$product, 'hyperv']),
                        'needsLink' => ! $hypervHasLink,
                        'linkHint' => 'Save the product with the Hyper-V provisioning module first.',
                        'emptyHint' => 'No Hyper-V templates are curated on any active server.',
                    ])
                @endif

                @php
                    $proxmoxUnionOptions = $proxmoxUnionOptions ?? [];
                    $proxmoxAllowedTemplates = $proxmoxAllowedTemplates ?? [];
                    $proxmoxIsProxmoxProduct = $proxmoxIsProxmoxProduct ?? false;
                    $proxmoxHasLink = $proxmoxHasLink ?? false;
                @endphp
                @if ($proxmoxIsProxmoxProduct)
                    @include('admin.products.partials._template-restriction', [
                        'prefix' => 'proxmox',
                        'title' => 'Proxmox VE templates (this product)',
                        'options' => array_map(
                            static fn (array $t): array => [
                                'value' => (string) $t['vmid'],
                                'label' => (string) $t['label'],
                                'meta' => trim((string) ($t['node'] ?? '')) !== '' ? (string) $t['node'] : null,
                            ],
                            $proxmoxUnionOptions,
                        ),
                        'allowed' => $proxmoxAllowedTemplates,
                        'saveUrl' => route('admin.products.modules.templates', [$product, 'proxmox']),
                        'needsLink' => ! $proxmoxHasLink,
                        'linkHint' => 'Save the product with the Proxmox VE provisioning module first.',
                        'emptyHint' => 'No Proxmox VE templates are curated on any active server. Curate them on the server\'s edit page first.',
                    ])
                @endif

                @php
                    $virtualizorUnionOptions = $virtualizorUnionOptions ?? [];
                    $virtualizorAllowedTemplates = $virtualizorAllowedTemplates ?? [];
                    $virtualizorIsVirtualizorProduct = $virtualizorIsVirtualizorProduct ?? false;
                    $virtualizorHasLink = $virtualizorHasLink ?? false;
                @endphp
                @if ($virtualizorIsVirtualizorProduct)
                    @include('admin.products.partials._template-restriction', [
                        'prefix' => 'virtualizor',
                        'title' => 'Virtualizor OS templates (this product)',
                        'options' => array_map(
                            static fn (array $o): array => ['value' => (string) $o['id'], 'label' => (string) $o['label'], 'meta' => null],
                            $virtualizorUnionOptions,
                        ),
                        'allowed' => $virtualizorAllowedTemplates,
                        'saveUrl' => route('admin.products.modules.templates', [$product, 'virtualizor']),
                        'needsLink' => ! $virtualizorHasLink,
                        'linkHint' => 'Save the product with the Virtualizor provisioning module first.',
                        'emptyHint' => 'No Virtualizor OS templates are curated on any active server. Curate them on the server\'s edit page first.',
                    ])
                @endif

                {{-- Product-level default template per compute module (Proxmox VE,
                     Virtualizor). Merge-saves only the module's template key. --}}
                @foreach (($computeTemplateDefaults ?? []) as $default)
                    @include('admin.products.partials._compute-default-template', $default)
                @endforeach
            </div>
        </div>
    </x-adminlte.partials.form-card>

    {{-- Upgrade Paths: a separate card rendered AFTER the update form closes.
         Paths are their own entity with their own add/remove forms, so nesting
         them inside the single product form would produce invalid nested-form
         HTML and hijack the header Save button. Bootstrap toggles this pane by
         id from its tab button; the .tab-content wrapper is what hides it
         while another tab is active (.tab-content > .tab-pane { display:none }). --}}
    @php
        $directionLabels = ['upgrade' => 'Upgrade', 'downgrade' => 'Downgrade', 'both' => 'Both'];
        $directionBadges = ['upgrade' => 'text-bg-primary', 'downgrade' => 'text-bg-warning', 'both' => 'text-bg-info'];
        $upgradeColumns = [
            [
                'key' => 'upgrade',
                'heading' => 'Upgrade products',
                'empty' => 'No upgrade targets configured.',
                'addLabel' => 'Add an upgrade target',
                'defaultDirection' => 'upgrade',
                'paths' => $upgradePaths->whereIn('direction', ['upgrade', 'both']),
            ],
            [
                'key' => 'downgrade',
                'heading' => 'Downgrade products',
                'empty' => 'No downgrade targets configured.',
                'addLabel' => 'Add a downgrade target',
                'defaultDirection' => 'downgrade',
                'paths' => $upgradePaths->whereIn('direction', ['downgrade', 'both']),
            ],
        ];
    @endphp
    <div class="tab-content">
        <div class="tab-pane fade {{ $activeTab === 'upgrade-paths' ? 'show active' : '' }}"
             id="edit-pane-upgrade-paths" role="tabpanel" aria-labelledby="edit-tab-upgrade-paths">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> Upgrade Paths</h3>
                    <div class="card-tools">
                        <span class="text-muted small">Which products this one may upgrade or downgrade to.</span>
                    </div>
                </div>
                <div class="card-body">
                    <div class="row">
                        @foreach ($upgradeColumns as $column)
                            <div class="col-md-6" data-upgrade-column="{{ $column['key'] }}">
                                <h4 class="h6 text-uppercase text-muted mb-2">{{ $column['heading'] }}</h4>

                                <ul class="list-group list-group-flush mb-3" data-upgrade-list="{{ $column['key'] }}">
                                    @forelse ($column['paths'] as $path)
                                        <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                            <span>
                                                {{ $path->toProduct?->name ?? '—' }}
                                                <span class="badge {{ $directionBadges[$path->direction] ?? 'text-bg-secondary' }} ms-1">{{ $directionLabels[$path->direction] ?? $path->direction }}</span>
                                            </span>
                                            <form method="POST" action="{{ route('admin.products.upgrade-paths.destroy', [$product, $path]) }}" class="d-inline">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-outline-danger btn-icon" title="Remove" aria-label="Remove {{ $path->toProduct?->name }}">
                                                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                                                </button>
                                            </form>
                                        </li>
                                    @empty
                                        <li class="list-group-item px-0 text-muted">{{ $column['empty'] }}</li>
                                    @endforelse
                                </ul>

                                <form method="POST" action="{{ route('admin.products.upgrade-paths.store', $product) }}" class="row g-2 align-items-end">
                                    @csrf
                                    <input type="hidden" name="direction" value="{{ $column['key'] }}">
                                    <div class="col-12">
                                        <label class="form-label small text-muted mb-1" for="upgrade-target-{{ $column['key'] }}">{{ $column['addLabel'] }}</label>
                                        <select name="to_product_id" id="upgrade-target-{{ $column['key'] }}" class="form-select form-select-sm" required>
                                            <option value="">— Select product —</option>
                                            @foreach ($upgradeTargets as $target)
                                                <option value="{{ $target->id }}">{{ $target->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-12">
                                        <button type="submit" class="btn btn-sm btn-primary">
                                            <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Add
                                        </button>
                                    </div>
                                </form>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Per-link action forms (sync) and detach confirm modals: separate from
         the update form, referenced from the option cards via form= / modal
         triggers. --}}
    @foreach ($product->optionLinks as $link)
        @if ($link->group && ! in_array($link->group->type, \App\Models\ProductOptionGroup::CONTINUOUS_TYPES, true))
            <x-adminlte.partials.confirm-modal
                :id="'sync-link-' . $link->id"
                title="Sync values from group"
                :message="'Replace this product\'s values with the current values from ' . ($link->group?->name ?? 'the option group') . '? Per-product tweaks will be overwritten.'"
                method="POST"
                :action="route('admin.products.options.sync', [$product, $link])"
                confirm-label="Sync values"
                confirm-theme="primary"
            />
        @endif
        <x-adminlte.partials.confirm-modal
            :id="'detach-link-' . $link->id"
            title="Detach option group"
            :message="'Detach ' . ($link->group?->name ?? 'this option group') . ' from ' . $product->name . '? This removes the attached values and their price modifiers.'"
            :action="route('admin.products.options.detach', [$product, $link])"
            method="DELETE"
            confirm-label="Detach"
        />
    @endforeach

    {{-- One discard-changes guard for the three in-page actions that reload
         the page (option attach, module toggle / config save, template
         restriction save). The JS opens it from a hidden data-api trigger —
         the bundled build exposes no window.bootstrap object — and the
         modal's form submit is the confirm path; the action itself stays the
         flow's own fetch. --}}
    <button type="button" id="discard-changes-trigger" class="d-none"
            data-bs-toggle="modal" data-bs-target="#discard-changes-modal"></button>
    <x-adminlte.partials.confirm-modal
        id="discard-changes-modal"
        title="Discard unsaved changes?"
        message="You have unsaved changes to this product. Continuing with this action will discard them."
        method="POST"
        :action="'#'"
        confirm-label="Discard changes and continue"
        confirm-theme="warning"
    />

    @push('js')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                // Keep the active pane on the same tab after a save redirect or
                // the attach reload: track the visible tab in the hidden input
                // (submitted with the form) and in sessionStorage (survives the
                // client-side attach reload).
                var activeTabInput = document.getElementById('active-tab-input');
                var syncTab = function (name) {
                    if (activeTabInput) activeTabInput.value = name;
                    try { sessionStorage.setItem('product-edit-active-tab', name); } catch (e) {}
                };
                document.querySelectorAll('[data-bs-toggle="tab"]').forEach(function (tab) {
                    tab.addEventListener('shown.bs.tab', function () {
                        syncTab(tab.getAttribute('data-bs-target').replace('#edit-pane-', ''));
                    });
                });

                @if (! $errors->any())
                // Restore the tab the user was on before an attach reload. Not
                // run after validation errors — the server already re-opened
                // the pane that holds the problem.
                var storedTab = null;
                try { storedTab = sessionStorage.getItem('product-edit-active-tab'); } catch (e) {}
                if (storedTab) {
                    var restoreTab = document.getElementById('edit-tab-' + storedTab);
                    if (restoreTab) restoreTab.click();
                }
                @endif

                // Unsaved-changes guard. The tabs hide edits from view and the
                // attach / module buttons reload the page, so an unsaved
                // Details or Pricing edit is otherwise lost without a word.
                // The attach picker and the module config fields are excluded:
                // they are actions with their own submit, not product fields.
                var editForm = document.getElementById('product-edit-form');
                var dirty = false;
                var isActionField = function (target) {
                    if (!target || typeof target.closest !== 'function') return false;
                    return !!target.closest('.module-config-fields')
                        || !!target.closest('#hyperv-templates-card')
                        || target.id === 'option-group-select'
                        || target.id === 'new-link-customer-editable';
                };

                if (editForm) {
                    ['input', 'change'].forEach(function (type) {
                        editForm.addEventListener(type, function (e) {
                            if (!isActionField(e.target)) dirty = true;
                        });
                    });
                    editForm.addEventListener('submit', function () { dirty = false; });
                }

                window.addEventListener('beforeunload', function (e) {
                    if (!dirty) return;
                    e.preventDefault();
                    e.returnValue = '';
                });

                // Asked before an action that reloads the page. The answer is
                // async now — the shared confirm modal opens instead of the
                // native prompt — and confirming clears the dirty flag so the
                // beforeunload guard below does not prompt a second time.
                var discardModal = document.getElementById('discard-changes-modal');
                var discardTrigger = document.getElementById('discard-changes-trigger');
                var discardForm = discardModal ? discardModal.querySelector('form') : null;
                var discardConfirmBtn = discardModal ? discardModal.querySelector('button[type="submit"]') : null;
                var discardCancelBtn = discardModal ? discardModal.querySelector('.modal-footer [data-bs-dismiss="modal"]') : null;
                var discardResolve = null;
                var discardLabel = '';

                if (discardModal) {
                    // Opened from JS, so there is no relatedTarget: the flow
                    // about to run names the action on the confirm button.
                    discardModal.addEventListener('show.bs.modal', function () {
                        if (discardConfirmBtn && discardLabel) discardConfirmBtn.textContent = discardLabel;
                    });

                    // The form never navigates (action="#"): submitting it is
                    // the confirm path, which releases the pending flow.
                    if (discardForm) {
                        discardForm.addEventListener('submit', function (ev) {
                            ev.preventDefault();
                            dirty = false;

                            var resolve = discardResolve;
                            discardResolve = null;
                            if (discardCancelBtn) discardCancelBtn.click();
                            if (resolve) resolve(true);
                        });
                    }
                }

                var confirmDiscard = function (actionLabel) {
                    if (!dirty) return Promise.resolve(true);

                    return new Promise(function (resolve) {
                        discardResolve = resolve;
                        discardLabel = actionLabel || '';
                        discardTrigger.click();
                    });
                };

                var attachBtn = document.getElementById('option-attach-btn');
                var select = document.getElementById('option-group-select');

                if (attachBtn && select) {
                    attachBtn.addEventListener('click', function () {
                        if (!select.value) return;

                        confirmDiscard('Discard changes and attach').then(function (proceed) {
                            if (!proceed) return;

                            var data = new FormData();
                            data.append('_token', document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '');
                            data.append('option_group_id', select.value);
                            var editable = document.getElementById('new-link-customer-editable');
                            data.append('customer_editable', editable && editable.checked ? '1' : '0');

                            fetch('{{ route('admin.products.options.attach', $product) }}', { method: 'POST', body: data })
                                .finally(function () {
                                    window.location.href = '{{ route('admin.products.edit', $product) }}';
                                });
                        });
                    });
                }

                // Module enable/disable + config save run via fetch (no nested
                // forms inside the single update form — same pattern as the
                // option attach picker). redirect:'manual' keeps the
                // controller's flash / validation errors in the session so
                // they render after we navigate back to the edit page.
                var csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
                var moduleAction = function (url, method, data) {
                    confirmDiscard('Discard changes and continue').then(function (proceed) {
                        if (!proceed) return;

                        data.append('_token', csrf);
                        fetch(url, { method: method, body: data, redirect: 'manual' })
                            .finally(function () {
                                window.location.href = '{{ route('admin.products.edit', $product) }}';
                            });
                    });
                };

                document.querySelectorAll('[data-module-toggle]').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        moduleAction(btn.dataset.url, 'POST', new FormData());
                    });
                });

                document.querySelectorAll('.module-config-save').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        var data = new FormData();
                        var container = btn.closest('.border');
                        container.querySelectorAll('.module-config-fields input, .module-config-fields select, .module-config-fields textarea').forEach(function (field) {
                            if (field.type === 'checkbox') {
                                if (field.checked) data.append(field.name, field.value);
                            } else {
                                data.append(field.name, field.value);
                            }
                        });
                        moduleAction(btn.dataset.url, 'PUT', data);
                    });
                });

                // Per-product template restriction save (own fetch PUT, merge-save).
                // Generic over every restriction card on the page, so Hyper-V and
                // Proxmox VE share one code path.
                document.querySelectorAll('[data-template-restriction]').forEach(function (card) {
                    var prefix = card.dataset.prefix;
                    var saveBtn = card.querySelector('#' + prefix + '-templates-save');
                    if (!saveBtn) return;

                    saveBtn.addEventListener('click', function () {
                        confirmDiscard('Discard changes and save').then(function (proceed) {
                            if (!proceed) return;

                            var modeAll = document.getElementById(prefix + '-mode-all');
                            var isAll = modeAll && modeAll.checked;
                            var errorEl = document.getElementById(prefix + '-templates-error');
                            if (errorEl) { errorEl.style.display = 'none'; errorEl.textContent = ''; }
                            if (!isAll) {
                                var checked = card.querySelectorAll('.' + prefix + '-template-checkbox:checked');
                                if (checked.length === 0) {
                                    if (errorEl) { errorEl.textContent = 'Select at least one template or choose "All curated templates".'; errorEl.style.display = 'block'; }
                                    return;
                                }
                            }
                            var data = new FormData();
                            data.append('_token', csrf);
                            data.append('_method', 'PUT');
                            if (!isAll) {
                                card.querySelectorAll('.' + prefix + '-template-checkbox:checked').forEach(function (cb) { data.append('allowed_templates[]', cb.value); });
                            }
                            fetch(saveBtn.dataset.url, { method: 'POST', body: data, redirect: 'manual' })
                                .finally(function () { window.location.href = '{{ route('admin.products.edit', $product) }}'; });
                        });
                    });
                });

                // The product-level default template is an Auto-mode concern:
                // a Manual product picks its template when the operator builds
                // the VM. Toggle the card with the Details dropdown immediately
                // (and on load, so it matches the stored mode server-side).
                (function () {
                    var moduleSelect = document.querySelector('select[name="provisioning_module"]');
                    if (!moduleSelect) return;

                    var syncDefaultTemplateCards = function () {
                        var parts = String(moduleSelect.value || '').split('|');
                        var slug = (parts[0] || '').toLowerCase();
                        var mode = (parts[1] || '').toLowerCase();

                        document.querySelectorAll('[data-compute-default]').forEach(function (card) {
                            var cardSlug = (card.getAttribute('data-compute-default-slug') || '').toLowerCase();
                            card.hidden = !(mode === 'auto' && slug === cardSlug);
                        });
                    };

                    moduleSelect.addEventListener('change', syncDefaultTemplateCards);
                    syncDefaultTemplateCards();
                })();

                // The selected module declares which product types are valid.
                // Manual/custom (and modules with no declared types) keep the
                // canonical list; the server repeats this check on submit.
                (function () {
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

                    // Server groups follow the module: a typed group is only
                    // valid for its own server type (manual/custom need Any).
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
                })();
            });
        </script>
    @endpush
@stop
