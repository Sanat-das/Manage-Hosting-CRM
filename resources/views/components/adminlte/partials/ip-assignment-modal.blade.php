@props([
    'id' => 'ip-assignment-modal',
    'ownerType' => 'hosting_account',
    'ownerId' => null,
    'mode' => 'assign',
    'allowPull' => null,
    'maxSelected' => 50,
    'multiple' => true,
    'triggerLabel' => 'Assign IPs',
    'showTrigger' => true,
    'subnets' => [],
    'vlans' => [],
    'ownerOptions' => [],
    'primary' => false,
])

@php
    // `allowPull` follows the mode unless the caller decides explicitly.
    $allowPull = $allowPull === null ? $mode === 'assign' : (bool) $allowPull;
    $multiple = (bool) $multiple;
    $primary = (bool) $primary;
    $showTrigger = (bool) $showTrigger;
    $maxSelected = max(1, (int) $maxSelected);
    $ownerId = $ownerId === null ? null : (int) $ownerId;
    $formId = $id . '-form';
    $pullFormId = $id . '-pull-form';
@endphp

{{--
    One popup for every "give this owner some IPs" surface. The trigger and the
    modal live together; callers decide the @can gate around the component.

    ownerId === null renders an owner selector built from $ownerOptions, whose
    values are "type:id" pairs, and the JS splits that pair into the two
    owner fields sent to all three endpoints.
--}}
<div class="mh-ip-assignment" data-ip-assignment data-ip-assignment-id="{{ $id }}">
    <style>
        #{{ $id }} [data-ip-results] :focus-visible,
        #{{ $id }} [data-ip-search]:focus-visible,
        #{{ $id }} [data-ip-subnet-filter]:focus-visible,
        #{{ $id }} [data-ip-vlan-filter]:focus-visible,
        #{{ $id }} [data-ip-owner-select]:focus-visible,
        #{{ $id }} [data-ip-pull-count]:focus-visible,
        #{{ $id }} button:focus-visible {
            outline: 2px solid var(--color-focus-ring);
            outline-offset: 2px;
        }
        #{{ $id }} [data-ip-results] { color: var(--color-text); }
        @media (prefers-reduced-motion: reduce) {
            #{{ $id }} *, #{{ $id }} *::before, #{{ $id }} *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: 0.01ms !important;
                scroll-behavior: auto !important;
            }
        }
    </style>

    @if ($showTrigger)
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#{{ $id }}">{{ $triggerLabel }}</button>
    @endif

    <x-adminlte-modal :id="$id" title="IP assignment" size="lg">
        <form method="POST" action="{{ route('admin.ip-addresses.assign-to-owner') }}" id="{{ $formId }}" data-ip-assign-form>
            @csrf
            <input type="hidden" name="owner_type" value="{{ $ownerType }}" data-ip-owner-type>
            <input type="hidden" name="owner_id" value="{{ $ownerId ?? '' }}" data-ip-owner-id>
            @if ($primary)
                <input type="hidden" name="primary_ip_id" value="" data-ip-primary-id>
            @endif

            @if ($ownerId === null)
                <div class="mb-3">
                    <label class="form-label" for="{{ $id }}-owner">Assign to <span class="mh-required" aria-hidden="true">*</span><span class="required-indicator sr-only"> (required)</span></label>
                    <select id="{{ $id }}-owner" class="form-select form-select-sm" data-ip-owner-select required>
                        <option value="">Choose an owner…</option>
                        @foreach ($ownerOptions as $option)
                            <option value="{{ $option['value'] ?? '' }}">{{ $option['label'] ?? '' }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            <div class="row g-2 align-items-center mb-2">
                <div class="col-md-3">
                    <select class="form-select form-select-sm" data-ip-subnet-filter aria-label="Filter by subnet">
                        <option value="">All subnets</option>
                        @foreach ($subnets as $subnet)
                            @php
                                $subnetIsArray = is_array($subnet);
                                $subnetId = $subnetIsArray ? ($subnet['id'] ?? '') : ($subnet->id ?? '');
                                $subnetLabel = $subnetIsArray
                                    ? ($subnet['label'] ?? $subnet['subnet_cidr'] ?? '')
                                    : (($subnet->subnet_cidr ?? '') . (($subnet->name ?? '') !== '' ? ' — ' . $subnet->name : ''));
                            @endphp
                            <option value="{{ $subnetId }}">{{ $subnetLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <select class="form-select form-select-sm" data-ip-vlan-filter aria-label="Filter by VLAN">
                        <option value="">All VLANs</option>
                        @foreach ($vlans as $vlan)
                            <option value="{{ $vlan['value'] ?? '' }}">{{ $vlan['label'] ?? '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                        <input type="search" class="form-control" data-ip-search
                               placeholder="Search the free pool — e.g. 10.1.3.133" autocomplete="off"
                               aria-label="Search available IPs">
                        <button type="button" class="btn btn-outline-secondary" data-ip-search-clear title="Clear" aria-label="Clear search">×</button>
                    </div>
                </div>
            </div>

            <div class="border rounded p-2 mb-2" style="max-height: 260px; overflow-y: auto;" data-ip-results>
                <div class="text-muted small text-center py-3" data-ip-placeholder>Select a subnet or type at least 2 characters…</div>
            </div>

            <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
                <span class="text-muted small" data-ip-count aria-live="polite"></span>
                <span class="text-muted small d-none" data-ip-limit>Maximum {{ $maxSelected }} IPs can be selected.</span>
            </div>

            <div class="mb-2 d-none" data-ip-selected-wrap>
                <div class="small text-muted mb-1">Selected (<span data-ip-selected-count>0</span>):</div>
                <div class="d-flex flex-wrap gap-1 mb-2" data-ip-chips></div>
            </div>

            <div class="alert alert-danger py-2 px-3 small mb-2 d-none" data-ip-error role="alert" aria-live="assertive"></div>
            <div class="alert alert-success py-2 px-3 small mb-2 d-none" data-ip-success role="status" aria-live="polite"></div>
        </form>

        @if ($allowPull)
            <form method="POST" action="{{ route('admin.ip-addresses.pull-next') }}" id="{{ $pullFormId }}" class="mt-2" data-ip-pull-form>
                @csrf
                <input type="hidden" name="owner_type" value="{{ $ownerType }}" data-ip-pull-owner-type>
                <input type="hidden" name="owner_id" value="{{ $ownerId ?? '' }}" data-ip-pull-owner-id>
                <input type="hidden" name="subnet_id" value="" data-ip-pull-subnet disabled>
                <input type="hidden" name="vlan_id" value="" data-ip-pull-vlan disabled>
                <div class="input-group input-group-sm" style="max-width: 20rem;">
                    <input type="number" name="count" min="1" max="10" value="1" class="form-control"
                           style="max-width: 5rem;" title="Number of IPs to pull" aria-label="Number of IPs to pull"
                           data-ip-pull-count>
                    <button type="submit" class="btn btn-primary btn-sm" data-ip-pull-submit>
                        <i class="bi bi-lightning me-1" aria-hidden="true"></i> Pull Next Available
                    </button>
                </div>
            </form>
        @endif

        <x-slot name="footer">
            <div class="d-flex gap-2 justify-content-end w-100 flex-wrap">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" form="{{ $formId }}" class="btn btn-primary" data-ip-assign-submit disabled>
                    <i class="bi bi-link-45deg me-1" aria-hidden="true"></i> Assign selected
                </button>
            </div>
        </x-slot>
    </x-adminlte-modal>

    @push('js')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                (function () {
                    var modal = document.getElementById(@json($id));
                    if (!modal) return;

                    var config = {
                        id: @json($id),
                        availableUrl: @json(route('admin.ip-addresses.available')),
                        assignUrl: @json(route('admin.ip-addresses.assign-to-owner')),
                        pullUrl: @json(route('admin.ip-addresses.pull-next')),
                        showUrlTemplate: @json(route('admin.ip-addresses.show', '__IP_ID__')),
                        mode: @json($mode),
                        ownerType: @json($ownerType),
                        ownerId: @json($ownerId),
                        maxSelected: {{ (int) $maxSelected }},
                        multiple: @json($multiple),
                        primary: @json($primary),
                        limit: 100
                    };

                    function q(selector) { return modal.querySelector(selector); }

                    var form = q('[data-ip-assign-form]');
                    var pullForm = q('[data-ip-pull-form]');
                    var search = q('[data-ip-search]');
                    var subnetFilter = q('[data-ip-subnet-filter]');
                    var vlanFilter = q('[data-ip-vlan-filter]');
                    var clearBtn = q('[data-ip-search-clear]');
                    var results = q('[data-ip-results]');
                    var countEl = q('[data-ip-count]');
                    var limitNote = q('[data-ip-limit]');
                    var selectedWrap = q('[data-ip-selected-wrap]');
                    var selectedCountEl = q('[data-ip-selected-count]');
                    var chipsEl = q('[data-ip-chips]');
                    var assignBtn = q('[data-ip-assign-submit]');
                    var pullBtn = q('[data-ip-pull-submit]');
                    var pullSubnet = q('[data-ip-pull-subnet]');
                    var pullVlan = q('[data-ip-pull-vlan]');
                    var ownerSelect = q('[data-ip-owner-select]');
                    var primaryHidden = q('[data-ip-primary-id]');
                    var errorEl = q('[data-ip-error]');
                    var successEl = q('[data-ip-success]');

                    if (!form || !search || !results || !chipsEl || !assignBtn) return;

                    var selected = new Map(); // String(id) -> result row
                    var lastResults = [];
                    var lastQuery = '';
                    var primaryId = null;
                    var timer = null;
                    var controller = null;

                    function esc(value) {
                        return String(value == null ? '' : value)
                            .replace(/&/g, '&amp;')
                            .replace(/</g, '&lt;')
                            .replace(/>/g, '&gt;')
                            .replace(/"/g, '&quot;')
                            .replace(/'/g, '&#39;');
                    }

                    function ownerPair() {
                        var type = config.ownerType;
                        var id = config.ownerId;
                        if (ownerSelect && ownerSelect.value) {
                            var raw = ownerSelect.value;
                            var pos = raw.indexOf(':');
                            if (pos > 0) {
                                type = raw.slice(0, pos);
                                id = raw.slice(pos + 1);
                            }
                        }
                        return { type: type, id: id };
                    }

                    function ownerReady() {
                        return !ownerSelect || ownerSelect.value !== '';
                    }

                    function syncOwnerHidden() {
                        var pair = ownerPair();
                        ['[data-ip-owner-type]', '[data-ip-pull-owner-type]'].forEach(function (selector) {
                            var field = q(selector);
                            if (field) field.value = pair.type;
                        });
                        ['[data-ip-owner-id]', '[data-ip-pull-owner-id]'].forEach(function (selector) {
                            var field = q(selector);
                            if (field) field.value = pair.id == null ? '' : String(pair.id);
                        });
                    }

                    function syncSubmit() {
                        assignBtn.disabled = !ownerReady() || selected.size === 0;
                        if (pullBtn) pullBtn.disabled = !ownerReady();
                        if (pullSubnet) {
                            var pullSubnetId = subnetFilter ? subnetFilter.value : '';
                            pullSubnet.value = pullSubnetId;
                            pullSubnet.disabled = !pullSubnetId;
                        }
                        if (pullVlan) {
                            var pullVlanId = vlanFilter ? vlanFilter.value : '';
                            pullVlan.value = pullVlanId;
                            pullVlan.disabled = !pullVlanId;
                        }
                        if (limitNote) limitNote.classList.toggle('d-none', selected.size < config.maxSelected);
                        results.querySelectorAll('[data-ip-row-checkbox]').forEach(function (checkbox) {
                            checkbox.disabled = selected.size >= config.maxSelected && !checkbox.checked;
                        });
                    }

                    var tones = {
                        available: { bg: 'var(--color-success-50)', fg: 'var(--color-success-700)', border: 'var(--color-success-600)' },
                        reserved: { bg: 'var(--color-warning-50)', fg: 'var(--color-warning-700)', border: 'var(--color-warning-600)' },
                        assigned: { bg: 'var(--color-danger-50)', fg: 'var(--color-danger-700)', border: 'var(--color-danger-600)' },
                        floating: { bg: 'var(--color-info-50)', fg: 'var(--color-info)', border: 'var(--color-info-600)' },
                        nat: { bg: 'var(--color-info-50)', fg: 'var(--color-info)', border: 'var(--color-info-600)' },
                        neutral: { bg: 'var(--color-bg-muted)', fg: 'var(--color-text-muted)', border: 'var(--color-border-strong)' }
                    };

                    function badge(text, tone) {
                        return '<span class="badge ms-1" style="font-weight:var(--font-weight-medium);background:'
                            + tone.bg + ';color:' + tone.fg + ';border:1px solid ' + tone.border + ';">' + esc(text) + '</span>';
                    }

                    function statusBadge(type) {
                        var key = String(type || 'available').toLowerCase();
                        return badge(key, tones[key] || tones.neutral);
                    }

                    function versionBadge(version) {
                        var value = String(version == null ? '' : version);
                        if (value === '' || value === '0') return '';
                        return badge(value === '4' || value === '6' ? 'IPv' + value : value, tones.neutral);
                    }

                    function setState(message, className) {
                        results.innerHTML = '<div class="' + className + ' small text-center py-3">' + message + '</div>';
                    }

                    function clearAlerts() {
                        [errorEl, successEl].forEach(function (el) {
                            if (!el) return;
                            el.classList.add('d-none');
                            el.innerHTML = '';
                        });
                    }

                    function renderSelected() {
                        if (selectedCountEl) selectedCountEl.textContent = String(selected.size);
                        if (selectedWrap) selectedWrap.classList.toggle('d-none', selected.size === 0);
                        chipsEl.innerHTML = '';
                        selected.forEach(function (ip, id) {
                            var chip = document.createElement('span');
                            chip.className = 'badge text-bg-primary d-inline-flex align-items-center gap-1 py-1 px-2';
                            chip.setAttribute('data-ip-chip', '');
                            chip.setAttribute('data-ip-id', id);

                            var label = document.createElement('code');
                            label.className = 'text-white';
                            label.textContent = ip.ip_address || id;
                            chip.appendChild(label);

                            var remove = document.createElement('button');
                            remove.type = 'button';
                            remove.className = 'btn-close btn-close-white ms-1';
                            remove.style.fontSize = '0.6rem';
                            remove.setAttribute('aria-label', 'Remove ' + (ip.ip_address || id));
                            remove.addEventListener('click', function () {
                                selected.delete(id);
                                if (primaryId === id) primaryId = null;
                                renderSelected();
                                render(lastResults, lastQuery);
                            });
                            chip.appendChild(remove);

                            var hidden = document.createElement('input');
                            hidden.type = 'hidden';
                            hidden.name = 'ip_address_ids[]';
                            hidden.value = id;
                            chip.appendChild(hidden);
                            chipsEl.appendChild(chip);
                        });
                        if (primaryHidden) primaryHidden.value = primaryId || '';
                        syncOwnerHidden();
                        syncSubmit();
                    }

                    function render(ips, query) {
                        lastResults = ips;
                        lastQuery = query;
                        results.innerHTML = '';
                        if (!ips.length) {
                            setState('No free IPs match <code>' + esc(query) + '</code>.', 'text-muted');
                            if (countEl) countEl.textContent = '0 results';
                            syncSubmit();
                            return;
                        }

                        ips.forEach(function (ip) {
                            var id = String(ip.id);
                            var isSelected = selected.has(id);
                            var checkboxId = config.id + '-ip-' + id;
                            var row = document.createElement('div');
                            row.className = 'form-check d-flex align-items-start gap-2 py-1';

                            var checkbox = document.createElement('input');
                            checkbox.className = 'form-check-input mt-1';
                            checkbox.type = 'checkbox';
                            checkbox.value = id;
                            checkbox.id = checkboxId;
                            checkbox.checked = isSelected;
                            checkbox.setAttribute('data-ip-row-checkbox', '');
                            row.appendChild(checkbox);

                            var subnet = ip.subnet_cidr || ip.subnet_name || 'no subnet';
                            if (ip.subnet_cidr && ip.subnet_name) subnet = ip.subnet_cidr + ' (' + ip.subnet_name + ')';
                            var link = config.showUrlTemplate.replace('__IP_ID__', encodeURIComponent(id));
                            var html = '<a href="' + esc(link) + '" target="_blank" rel="noopener noreferrer" class="fw-medium"><code>'
                                + esc(ip.ip_address) + '</code></a>'
                                + versionBadge(ip.ip_version)
                                + statusBadge(ip.type)
                                + (ip.vlan_tag != null ? badge((String(ip.vlan_name || '').trim() || ('VLAN ' + ip.vlan_tag)) + ' (' + ip.vlan_tag + ')', tones.neutral) : '')
                                + ' <span class="text-muted">— ' + esc(subnet)
                                + (ip.ptr_record ? ' · ' + esc(ip.ptr_record) : '') + '</span>';
                            if (config.primary) {
                                html += '<span class="ms-2 d-inline-flex align-items-center gap-1"><input type="radio" name="'
                                    + esc(config.id) + '-primary" value="' + esc(id) + '" data-ip-primary-radio'
                                    + ' style="width:0.9rem;height:0.9rem;margin:0;accent-color:var(--color-primary);"'
                                    + (isSelected ? '' : ' disabled')
                                    + (primaryId === id ? ' checked' : '')
                                    + ' aria-label="Primary IP ' + esc(ip.ip_address) + '"> <span class="text-muted">Primary</span></span>';
                            }

                            var label = document.createElement('label');
                            label.className = 'form-check-label small w-100';
                            label.setAttribute('for', checkboxId);
                            label.innerHTML = html;
                            row.appendChild(label);
                            results.appendChild(row);

                            checkbox.addEventListener('change', function () {
                                if (checkbox.checked) {
                                    if (!config.multiple) {
                                        selected.clear();
                                        primaryId = null;
                                    }
                                    if (selected.size >= config.maxSelected && !selected.has(id)) {
                                        checkbox.checked = false;
                                        return;
                                    }
                                    selected.set(id, ip);
                                    if (config.primary && !primaryId) primaryId = id;
                                } else {
                                    selected.delete(id);
                                    if (primaryId === id) primaryId = null;
                                }
                                renderSelected();
                                render(lastResults, lastQuery);
                            });

                            if (config.primary) {
                                var radio = label.querySelector('[data-ip-primary-radio]');
                                if (radio) radio.addEventListener('change', function () {
                                    primaryId = id;
                                    renderSelected();
                                });
                            }
                        });

                        if (countEl) {
                            countEl.textContent = ips.length + ' results'
                                + (ips.length >= config.limit ? ' — narrow search for more' : '');
                        }
                        syncSubmit();
                    }

                    function fetchResults(query) {
                        if (controller) controller.abort();
                        clearAlerts();
                        var subnetId = subnetFilter ? subnetFilter.value : '';
                        var vlanId = vlanFilter ? vlanFilter.value : '';
                        if (query.length < 2 && !subnetId && !vlanId) {
                            setState('Select a subnet or type at least 2 characters…', 'text-muted');
                            if (countEl) countEl.textContent = '';
                            lastResults = [];
                            syncSubmit();
                            return;
                        }

                        setState('<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> Searching…', 'text-muted');
                        controller = new AbortController();
                        var url = new URL(config.availableUrl, window.location.origin);
                        url.searchParams.set('q', query);
                        url.searchParams.set('limit', String(config.limit));
                        url.searchParams.set('mode', config.mode);
                        if (subnetId) url.searchParams.set('subnet_id', subnetId);
                        if (vlanId) url.searchParams.set('vlan_id', vlanId);
                        var pair = ownerPair();
                        url.searchParams.set('owner_type', pair.type);
                        if (pair.id !== null && pair.id !== '') url.searchParams.set('owner_id', String(pair.id));

                        fetch(url.toString(), {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            signal: controller.signal
                        }).then(function (response) {
                            if (!response.ok) throw new Error('search failed');
                            return response.json();
                        }).then(function (data) {
                            var items = Array.isArray(data) ? data
                                : (data && Array.isArray(data.results) ? data.results : []);
                            render(items, query);
                        }).catch(function (error) {
                            if (error && error.name === 'AbortError') return;
                            setState('Search failed — try again.', 'text-danger');
                            if (countEl) countEl.textContent = '';
                            lastResults = [];
                        });
                    }

                    function debouncedFetch(immediate) {
                        clearTimeout(timer);
                        var query = search.value.trim();
                        if (immediate) {
                            fetchResults(query);
                        } else {
                            timer = setTimeout(function () { fetchResults(query); }, 300);
                        }
                    }

                    function parseBody(response) {
                        return response.text().then(function (text) {
                            if (!text) return {};
                            try { return JSON.parse(text); } catch (error) { return {}; }
                        });
                    }

                    function showFailures(data, fallback) {
                        if (!errorEl) return;
                        var lines = [];
                        var failures = data && (Array.isArray(data.failed) ? data.failed
                            : (Array.isArray(data.failures) ? data.failures
                            : (Array.isArray(data.errors) ? data.errors : null)));
                        if (failures && failures.length) {
                            failures.forEach(function (item) {
                                if (typeof item === 'string') {
                                    lines.push('<li>' + esc(item) + '</li>');
                                    return;
                                }
                                var address = item.ip_address || item.ip || (item.id != null ? '#' + item.id : 'IP');
                                var message = item.message || item.error || item.reason || 'failed';
                                lines.push('<li><code>' + esc(address) + '</code>: ' + esc(message) + '</li>');
                            });
                        } else if (data && data.errors && typeof data.errors === 'object') {
                            Object.keys(data.errors).forEach(function (key) {
                                var value = data.errors[key];
                                lines.push('<li>' + esc(key) + ': '
                                    + esc(Array.isArray(value) ? value.join(', ') : value) + '</li>');
                            });
                        } else {
                            lines.push('<li>' + esc((data && data.message) || fallback) + '</li>');
                        }
                        errorEl.innerHTML = '<div class="fw-semibold mb-1">Some IPs could not be assigned:</div><ul class="mb-0 ps-3">'
                            + lines.join('') + '</ul>';
                        errorEl.classList.remove('d-none');
                    }

                    function postForm(url, formElement, onError) {
                        clearAlerts();
                        fetch(url, {
                            method: 'POST',
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            body: new FormData(formElement),
                            credentials: 'same-origin'
                        }).then(function (response) {
                            return parseBody(response).then(function (data) {
                                if (!response.ok) throw { data: data };
                                return data;
                            });
                        }).then(function (data) {
                            if (data && data.ok === false) {
                                showFailures(data, 'None of the selected IPs could be assigned.');
                                return;
                            }
                            if (successEl) {
                                successEl.textContent = (data && data.message) || 'IPs assigned successfully.';
                                successEl.classList.remove('d-none');
                            }
                            window.setTimeout(function () { window.location.reload(); }, 500);
                        }).catch(function (error) {
                            showFailures(error && error.data ? error.data : null, 'The request failed. Please try again.');
                            if (onError) onError();
                        });
                    }

                    search.addEventListener('input', function () { debouncedFetch(false); });
                    if (subnetFilter) subnetFilter.addEventListener('change', function () { debouncedFetch(true); });
                    if (vlanFilter) vlanFilter.addEventListener('change', function () {
                        syncSubmit();
                        debouncedFetch(true);
                    });
                    if (clearBtn) clearBtn.addEventListener('click', function () {
                        search.value = '';
                        if (subnetFilter) subnetFilter.value = '';
                        if (vlanFilter) vlanFilter.value = '';
                        selected.clear();
                        primaryId = null;
                        renderSelected();
                        debouncedFetch(true);
                        search.focus();
                    });
                    if (ownerSelect) ownerSelect.addEventListener('change', function () {
                        syncOwnerHidden();
                        syncSubmit();
                        debouncedFetch(true);
                    });

                    modal.addEventListener('show.bs.modal', function () {
                        if (controller) controller.abort();
                        clearTimeout(timer);
                        selected.clear();
                        primaryId = null;
                        lastResults = [];
                        search.value = '';
                        if (subnetFilter) subnetFilter.value = '';
                        if (vlanFilter) vlanFilter.value = '';
                        if (ownerSelect) ownerSelect.value = '';
                        syncOwnerHidden();
                        clearAlerts();
                        renderSelected();
                        fetchResults('');
                    });

                    form.addEventListener('submit', function (event) {
                        event.preventDefault();
                        if (!ownerReady() || selected.size === 0) return;
                        var button = assignBtn;
                        button.disabled = true;
                        postForm(config.assignUrl, form, function () {
                            syncSubmit();
                        });
                    });

                    if (pullForm) pullForm.addEventListener('submit', function (event) {
                        event.preventDefault();
                        if (!ownerReady()) return;
                        if (pullBtn) pullBtn.disabled = true;
                        postForm(config.pullUrl, pullForm, function () {
                            syncSubmit();
                        });
                    });

                    renderSelected();
                    syncSubmit();
                })();
            });
        </script>
    @endpush
</div>
