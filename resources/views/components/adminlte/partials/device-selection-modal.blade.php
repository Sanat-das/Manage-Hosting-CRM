@props([
    'id' => 'device-selection-modal',
    'name' => 'device_id',
    'selectedDeviceId' => null,
    'selectedDeviceLabel' => '',
    'triggerLabel' => 'Select device',
    'showTrigger' => true,
    'allowClear' => true,
    'datacenters' => [],
    'racks' => [],
    'deviceTypes' => [],
    'statuses' => [],
    'searchUrl' => null,
    'showUrlTemplate' => null,
])

@php
    $showTrigger = (bool) $showTrigger;
    $allowClear = (bool) $allowClear;
    $selectedDeviceId = ($selectedDeviceId === null || $selectedDeviceId === '') ? null : (int) $selectedDeviceId;
    $selectedDeviceLabel = trim((string) ($selectedDeviceLabel ?? ''));
    if ($selectedDeviceId !== null && $selectedDeviceLabel === '') {
        $selectedDeviceLabel = '#' . $selectedDeviceId;
    }
    $searchUrl = $searchUrl ?: route('admin.devices.picker-search');
    $showUrlTemplate = $showUrlTemplate ?: route('admin.devices.show', ['device' => '__DEVICE_ID__']);
    $radioName = $id . '-device';
@endphp

{{--
    One popup for every "pick a single device" surface. The trigger and the
    modal live together; callers decide the @can gate around the component.

    No <form> lives inside the modal: callers render this component inside an
    existing edit form, and nested forms are dropped by the browser. Selection
    is written straight to the one hidden input named after $name.
--}}
<div class="mh-device-selection" data-device-selection data-device-selection-id="{{ $id }}">
    <style>
        #{{ $id }} [data-device-results] :focus-visible,
        #{{ $id }} [data-device-search]:focus-visible,
        #{{ $id }} select:focus-visible,
        #{{ $id }} button:focus-visible {
            outline: 2px solid var(--color-focus-ring);
            outline-offset: 2px;
        }
        #{{ $id }} [data-device-results] { color: var(--color-text); }
        @media (prefers-reduced-motion: reduce) {
            #{{ $id }} *, #{{ $id }} *::before, #{{ $id }} *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: 0.01ms !important;
                scroll-behavior: auto !important;
            }
        }
    </style>

    <input type="hidden" name="{{ $name }}" value="{{ $selectedDeviceId ?? '' }}" data-device-input>

    @if ($showTrigger)
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#{{ $id }}">{{ $triggerLabel }}</button>
        <div class="mt-1" data-device-trigger-summary>
            <input type="text" class="form-control form-control-sm {{ $selectedDeviceId !== null ? '' : 'text-muted' }}"
                   value="{{ $selectedDeviceLabel }}" data-device-display aria-label="Selected device"
                   placeholder="No device selected" readonly style="max-width: 22rem;">
        </div>
    @endif

    <x-adminlte-modal :id="$id" title="Select device" size="lg">
        <div class="row g-2 mb-2">
            <div class="col-6 col-md-3">
                <select class="form-select form-select-sm" data-device-datacenter-filter aria-label="Filter by datacenter">
                    <option value="">All datacenters</option>
                    @foreach ($datacenters as $option)
                        <option value="{{ $option['value'] ?? '' }}">{{ $option['label'] ?? '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3">
                <select class="form-select form-select-sm" data-device-rack-filter aria-label="Filter by rack">
                    <option value="">All racks</option>
                    @foreach ($racks as $option)
                        <option value="{{ $option['value'] ?? '' }}">{{ $option['label'] ?? '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3">
                <select class="form-select form-select-sm" data-device-type-filter aria-label="Filter by device type">
                    <option value="">All device types</option>
                    @foreach ($deviceTypes as $option)
                        <option value="{{ $option['value'] ?? '' }}">{{ $option['label'] ?? '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3">
                <select class="form-select form-select-sm" data-device-status-filter aria-label="Filter by status">
                    <option value="">All statuses</option>
                    @foreach ($statuses as $option)
                        <option value="{{ $option['value'] ?? '' }}">{{ $option['label'] ?? '' }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="input-group input-group-sm mb-2">
            <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
            <input type="search" class="form-control" data-device-search
                   placeholder="Search by asset tag, serial or model…" autocomplete="off"
                   aria-label="Search devices">
            <button type="button" class="btn btn-outline-secondary" data-device-search-clear title="Clear" aria-label="Clear search">×</button>
        </div>

        <div class="border rounded p-2 mb-2" style="max-height: 300px; overflow-y: auto;" data-device-results>
            @if ($selectedDeviceId !== null)
                <div class="form-check d-flex align-items-start gap-2 py-1" data-device-row>
                    <input class="form-check-input mt-1" type="radio" name="{{ $radioName }}"
                           value="{{ $selectedDeviceId }}" id="{{ $id }}-initial-{{ $selectedDeviceId }}"
                           checked data-device-row-radio
                           aria-label="Selected device {{ $selectedDeviceLabel }}">
                    <label class="form-check-label small w-100" for="{{ $id }}-initial-{{ $selectedDeviceId }}">
                        <a href="{{ str_replace('__DEVICE_ID__', (string) $selectedDeviceId, $showUrlTemplate) }}"
                           target="_blank" rel="noopener noreferrer" class="fw-medium">{{ $selectedDeviceLabel }}</a>
                        <span class="text-muted small d-block">Currently selected</span>
                    </label>
                </div>
            @else
                <div class="text-muted small text-center py-3" data-device-placeholder>Choose a filter or type at least 2 characters…</div>
            @endif
        </div>

        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
            <span class="text-muted small" data-device-count aria-live="polite"></span>
        </div>

        <div class="mb-2 d-flex align-items-center gap-2 flex-wrap {{ $selectedDeviceId !== null ? '' : 'd-none' }}" data-device-selected-wrap>
            <span class="small text-muted">Selected device:</span>
            <span class="badge text-bg-primary py-1 px-2" data-device-selected-badge>{{ $selectedDeviceLabel }}</span>
            @if ($allowClear)
                <button type="button" class="btn btn-sm btn-outline-secondary" data-device-clear>Clear selection</button>
            @endif
        </div>

        <div class="alert alert-danger py-2 px-3 small mb-2 d-none" data-device-error role="alert" aria-live="assertive"></div>

        <x-slot name="footer">
            <div class="d-flex gap-2 justify-content-end w-100 flex-wrap">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal" data-device-select-submit {{ $selectedDeviceId !== null ? '' : 'disabled' }}>Select device</button>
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
                        searchUrl: @json($searchUrl),
                        showUrlTemplate: @json($showUrlTemplate),
                        radioName: @json($radioName),
                        limit: 100
                    };

                    function q(selector) { return modal.querySelector(selector); }

                    var root = document.querySelector('[data-device-selection-id="' + config.id + '"]');
                    var input = root ? root.querySelector('[data-device-input]') : null;
                    var triggerSummary = root ? root.querySelector('[data-device-trigger-summary]') : null;
                    var display = root ? root.querySelector('[data-device-display]') : null;
                    var search = q('[data-device-search]');
                    var clearBtn = q('[data-device-search-clear]');
                    var results = q('[data-device-results]');
                    var countEl = q('[data-device-count]');
                    var wrap = q('[data-device-selected-wrap]');
                    var badge = q('[data-device-selected-badge]');
                    var clearSelectionBtn = q('[data-device-clear]');
                    var submitBtn = q('[data-device-select-submit]');
                    var errorEl = q('[data-device-error]');
                    var filters = [
                        q('[data-device-datacenter-filter]'),
                        q('[data-device-rack-filter]'),
                        q('[data-device-type-filter]'),
                        q('[data-device-status-filter]')
                    ];

                    if (!input || !search || !results || !badge || !submitBtn) return;

                    var selectedId = input.value ? String(input.value) : '';
                    var lastResults = [];
                    var lastQuery = '';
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

                    function hasFilter() {
                        return filters.some(function (filter) { return !!(filter && filter.value); });
                    }

                    var statusTones = {
                        ordered: { bg: 'var(--color-bg-muted)', fg: 'var(--color-text-muted)', border: 'var(--color-border-strong)' },
                        received: { bg: 'var(--color-info-50)', fg: 'var(--color-info)', border: 'var(--color-info-600)' },
                        in_stock: { bg: 'var(--color-info-50)', fg: 'var(--color-info)', border: 'var(--color-info-600)' },
                        installed: { bg: 'var(--color-success-50)', fg: 'var(--color-success-700)', border: 'var(--color-success-600)' },
                        assigned: { bg: 'var(--color-success-50)', fg: 'var(--color-success-700)', border: 'var(--color-success-600)' },
                        maintenance: { bg: 'var(--color-warning-50)', fg: 'var(--color-warning-700)', border: 'var(--color-warning-600)' },
                        retired: { bg: 'var(--color-danger-50)', fg: 'var(--color-danger-700)', border: 'var(--color-danger-600)' },
                        disposed: { bg: 'var(--color-danger-50)', fg: 'var(--color-danger-700)', border: 'var(--color-danger-600)' }
                    };
                    var categoryTones = {
                        server: { bg: 'var(--color-info-50)', fg: 'var(--color-info)', border: 'var(--color-info-600)' },
                        switch: { bg: 'var(--color-info-50)', fg: 'var(--color-info)', border: 'var(--color-info-600)' },
                        pdu: { bg: 'var(--color-warning-50)', fg: 'var(--color-warning-700)', border: 'var(--color-warning-600)' },
                        other_hardware: { bg: 'var(--color-bg-muted)', fg: 'var(--color-text-muted)', border: 'var(--color-border-strong)' }
                    };
                    var neutralTone = { bg: 'var(--color-bg-muted)', fg: 'var(--color-text-muted)', border: 'var(--color-border-strong)' };

                    function pill(text, tone) {
                        var value = String(text == null ? '' : text);
                        if (value === '') return '';
                        var colors = tone || neutralTone;
                        return '<span class="badge ms-1" style="font-size:var(--text-xs);font-weight:var(--font-weight-medium);background:'
                            + colors.bg + ';color:' + colors.fg + ';border:1px solid ' + colors.border + ';">' + esc(value) + '</span>';
                    }

                    function metaLine(device) {
                        var head = [device.manufacturer_name, device.model].filter(Boolean).join(' ');
                        var place = [device.datacenter_name, device.rack_name].filter(Boolean).join(' / ');
                        var parts = [];
                        if (head) parts.push(esc(head));
                        if (device.serial_number) parts.push(esc(device.serial_number));
                        if (place) parts.push(esc(place));
                        return parts.join(' · ');
                    }

                    function setState(message, className) {
                        results.innerHTML = '<div class="' + className + ' small text-center py-3">' + message + '</div>';
                    }

                    function clearError() {
                        if (!errorEl) return;
                        errorEl.classList.add('d-none');
                        errorEl.textContent = '';
                    }

                    function showError(message) {
                        if (!errorEl) return;
                        errorEl.textContent = message;
                        errorEl.classList.remove('d-none');
                    }

                    function updateTriggerSummary(label) {
                        if (display) display.value = label || '';
                        if (!triggerSummary) return;
                        triggerSummary.querySelector('input')?.classList.toggle('text-muted', !label);
                    }

                    function syncSelectionUi() {
                        input.value = selectedId;
                        if (wrap) wrap.classList.toggle('d-none', selectedId === '');
                        if (submitBtn) submitBtn.disabled = selectedId === '';
                    }

                    function render(devices) {
                        lastResults = devices;
                        results.innerHTML = '';

                        if (!devices.length) {
                            setState('No devices match <code>' + esc(lastQuery) + '</code>.', 'text-muted');
                            if (countEl) countEl.textContent = '0 results';
                            return;
                        }

                        devices.forEach(function (device) {
                            var id = String(device.id);
                            var rowId = config.id + '-device-' + id;
                            var row = document.createElement('div');
                            row.className = 'form-check d-flex align-items-start gap-2 py-1';

                            var radio = document.createElement('input');
                            radio.className = 'form-check-input mt-1';
                            radio.type = 'radio';
                            radio.name = config.radioName;
                            radio.value = id;
                            radio.id = rowId;
                            radio.checked = id === selectedId;
                            radio.setAttribute('data-device-row-radio', '');
                            radio.setAttribute('aria-label', 'Select ' + (device.asset_tag || ('device ' + id)));
                            row.appendChild(radio);

                            var label = document.createElement('label');
                            label.className = 'form-check-label small w-100';
                            label.setAttribute('for', rowId);

                            var link = config.showUrlTemplate.replace('__DEVICE_ID__', encodeURIComponent(id));
                            var status = String(device.status || '');
                            var category = String(device.category || '');
                            label.innerHTML = '<a href="' + esc(link) + '" target="_blank" rel="noopener noreferrer" class="fw-medium">'
                                + esc(device.asset_tag || ('#' + id)) + '</a>'
                                + pill(device.status_label || status, statusTones[status])
                                + pill(device.device_type_name || category, categoryTones[category])
                                + '<span class="text-muted d-block">' + metaLine(device) + '</span>';
                            row.appendChild(label);
                            results.appendChild(row);

                            radio.addEventListener('change', function () {
                                if (!radio.checked) return;
                                selectedId = id;
                                var chosenLabel = String(device.asset_tag || ('#' + id))
                                    + (device.model ? ' — ' + device.model : '');
                                badge.textContent = chosenLabel;
                                updateTriggerSummary(chosenLabel);
                                syncSelectionUi();
                                render(lastResults);
                            });
                        });

                        if (countEl) {
                            countEl.textContent = devices.length + ' results'
                                + (devices.length >= config.limit ? ' — narrow search for more' : '');
                        }
                    }

                    function fetchResults(query) {
                        if (controller) controller.abort();
                        clearError();
                        lastQuery = query;

                        if (query.length < 2 && !hasFilter()) {
                            setState('Choose a filter or type at least 2 characters…', 'text-muted');
                            if (countEl) countEl.textContent = '';
                            lastResults = [];
                            return;
                        }

                        setState('<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> Searching…', 'text-muted');
                        controller = new AbortController();
                        var url = new URL(config.searchUrl, window.location.origin);
                        url.searchParams.set('q', query);
                        url.searchParams.set('limit', String(config.limit));
                        filters.forEach(function (filter) {
                            if (!filter || !filter.value) return;
                            var key = filter.getAttribute('data-device-datacenter-filter') !== null ? 'datacenter_id'
                                : filter.getAttribute('data-device-rack-filter') !== null ? 'rack_id'
                                : filter.getAttribute('data-device-type-filter') !== null ? 'device_type_id'
                                : 'status';
                            url.searchParams.set(key, filter.value);
                        });

                        fetch(url.toString(), {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            signal: controller.signal
                        }).then(function (response) {
                            if (!response.ok) throw new Error('search failed');
                            return response.json().catch(function () { return {}; });
                        }).then(function (data) {
                            var items = (data && Array.isArray(data.results)) ? data.results
                                : (Array.isArray(data) ? data : []);
                            render(items);
                        }).catch(function (error) {
                            if (error && error.name === 'AbortError') return;
                            setState('Search failed — try again.', 'text-danger');
                            if (countEl) countEl.textContent = '';
                            lastResults = [];
                            showError('Search failed — try again.');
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

                    if (clearSelectionBtn) clearSelectionBtn.addEventListener('click', function () {
                        selectedId = '';
                        badge.textContent = '';
                        updateTriggerSummary('');
                        syncSelectionUi();
                        render(lastResults);
                    });

                    search.addEventListener('input', function () { debouncedFetch(false); });
                    filters.forEach(function (filter) {
                        if (filter) filter.addEventListener('change', function () { debouncedFetch(true); });
                    });
                    if (clearBtn) clearBtn.addEventListener('click', function () {
                        search.value = '';
                        debouncedFetch(true);
                        search.focus();
                    });

                    modal.addEventListener('show.bs.modal', function () {
                        if (controller) controller.abort();
                        clearTimeout(timer);
                        // Reset the search surface only — the chosen device survives.
                        search.value = '';
                        filters.forEach(function (filter) { if (filter) filter.value = ''; });
                        clearError();
                        fetchResults('');
                    });

                    // Self-heal: after the modal closes, make the visible field
                    // reflect the hidden value even if the two ever diverge.
                    modal.addEventListener('hidden.bs.modal', function () {
                        selectedId = input.value ? String(input.value) : '';
                        updateTriggerSummary(badge ? badge.textContent : '');
                        syncSelectionUi();
                    });

                    syncSelectionUi();
                })();
            });
        </script>
    @endpush
</div>
