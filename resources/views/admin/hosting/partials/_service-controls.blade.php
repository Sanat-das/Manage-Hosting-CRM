{{--
    One capability-driven control panel for a hosting service.

    Contract variable: $controls (the ServiceControlsDescriptor::describe() array).
    The verbatim-copied status / move / account forms and the confirm modals also
    use the EDIT page's parent scope ($hostingAccount, $serviceInstance,
    $moveTargets, $packages), which @include inherits. Nothing else is passed in.

    Frozen JS hooks (verb values are emitted by the enabled-verb loop):
      root:        [data-service-controls] data-status-url data-action-url
                   data-credentials-url data-module-slug data-confirm-expected
      state:       [data-sc-state-pill] [data-sc-progress] [data-sc-progress-bar]
                   [data-sc-progress-label] [data-sc-progress-elapsed]
                   [data-sc-progress-message] [data-sc-notice] [data-sc-feedback]
      triggers:    [data-sc-action="create"] [data-sc-action="start"] [data-sc-action="stop"]
                   [data-sc-action="restart"] [data-sc-action="delete"]
                   [data-sc-action="reset_password"] [data-sc-action="credentials"]
                   [data-sc-action="retry"]
      forms:       [data-sc-form] [data-sc-form-action] — never data-sc-action on a form
      views:       [data-sc-view="restart"] [data-sc-view="delete"]
                   [data-sc-view="reset_password"] [data-sc-view="credentials"] [hidden]
      confirm:     [data-sc-confirm-input] [data-sc-confirm-submit]
      credentials: [data-sc-creds-username] [data-sc-creds-password] [data-sc-creds-show]
                   [data-sc-creds-copy] [data-sc-creds-feedback] [data-sc-creds-error]
      unavailable: [data-sc-unavailable] (closed <details>)
      modals:      data-bs-toggle / data-bs-target triggers; dismiss comes from
                   x-adminlte.partials.confirm-modal ([data-bs-dismiss]) — never bootstrap.Modal
--}}
@php
    $scAccount = $controls['state']['account'] ?? [];
    $scService = $controls['state']['service'] ?? null;
    $scVm = $controls['state']['vm'] ?? [];
    $scAction = $controls['state']['action'] ?? null;
    $scNotice = $controls['state']['notice'] ?? [];
    $scMachine = $controls['machine'] ?? [];
    $scEnabled = $scMachine['enabled'] ?? [];
    $scUnavailable = $scMachine['unavailable'] ?? [];
    $scSettings = $controls['account_settings'] ?? [];
    $scDanger = $controls['danger'] ?? [];
    $scCapabilities = $controls['capabilities'] ?? [];
    $scTools = $controls['tools'] ?? [];
    $scConsole = $scTools['console'] ?? [];
    $scCreds = $scTools['credentials'] ?? ($controls['state']['credentials'] ?? []);
    $scSlug = $controls['slug'] ?? '';

    $scByVerb = [];
    foreach ($scEnabled as $scEntry) {
        $scByVerb[$scEntry['verb']] = $scEntry;
    }

    $scViewVerbs = ['restart', 'delete', 'reset_password', 'credentials'];
    $scIcons = [
        'create' => 'bi-plus-circle',
        'start' => 'bi-play-circle',
        'stop' => 'bi-stop-circle',
        'restart' => 'bi-arrow-repeat',
        'delete' => 'bi-trash',
        'reset_password' => 'bi-key',
        'credentials' => 'bi-person-vcard',
        'retry' => 'bi-arrow-clockwise',
    ];
    $scTones = ['primary', 'success', 'info', 'warning', 'danger', 'secondary'];
@endphp

@once
    {{-- Inline, not @push('css'): this partial renders in the body, after the
         head's @stack('css'). Every class carries the sc- prefix; all values
         come from tokens.css. --}}
    <style>
        .sc-panel {
            border: 1px solid var(--color-border);
            border-radius: var(--radius-lg);
            background: var(--color-surface);
            padding: var(--space-4);
            margin-bottom: var(--space-3);
        }
        .sc-panel [hidden] { display: none !important; }
        .sc-panel__head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
        .sc-panel__slug { font-family: var(--font-mono); font-size: var(--text-xs); color: var(--color-text-muted); }
        .sc-state-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: var(--space-2) var(--space-3); margin-top: var(--space-3); }
        .sc-state-item { min-width: 0; }
        .sc-state-item__label { display: block; font-size: var(--text-xs); font-weight: var(--font-weight-medium); letter-spacing: var(--tracking-wide); text-transform: uppercase; color: var(--color-text-muted); }
        .sc-state-item__value { display: block; font-size: var(--text-sm); color: var(--color-text); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .sc-state-pill { font-size: var(--text-xs); font-weight: var(--font-weight-medium); }
        .sc-hint { display: block; margin-top: var(--space-1); font-size: var(--text-xs); line-height: var(--leading-normal); color: var(--color-text-muted); }
        .sc-hint .bi { color: var(--color-text-faint); }

        .sc-progress { margin-top: var(--space-3); padding: var(--space-2) var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-bg-subtle); }
        .sc-progress__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); margin-bottom: var(--space-1); }
        .sc-progress__label { font-size: var(--text-sm); font-weight: var(--font-weight-medium); color: var(--color-text); }
        .sc-progress__elapsed { font-size: var(--text-xs); color: var(--color-text-muted); font-variant-numeric: tabular-nums; }
        .sc-progress .progress { height: var(--space-2); border-radius: var(--radius-full); background: var(--color-bg-muted); }
        .sc-progress .progress-bar { background-color: var(--color-primary); transition: width var(--duration-base) var(--ease-default); }
        .sc-progress__message { margin-top: var(--space-1); font-size: var(--text-xs); color: var(--color-text-muted); }
        .sc-progress__message:empty { display: none; }

        .sc-actions { display: flex; flex-wrap: wrap; align-items: flex-start; gap: var(--space-2) var(--space-3); margin-top: var(--space-3); padding-top: var(--space-3); border-top: 1px solid var(--color-border); }
        .sc-actions__group { display: flex; flex-wrap: wrap; align-items: flex-start; gap: var(--space-2); }
        .sc-actions__label { display: block; width: 100%; margin-bottom: var(--space-1); font-size: var(--text-xs); font-weight: var(--font-weight-semibold); letter-spacing: var(--tracking-wide); text-transform: uppercase; color: var(--color-text-muted); }
        .sc-panel .btn { border-radius: var(--radius-md); font-weight: var(--font-weight-medium); transition: background-color var(--duration-fast) var(--ease-default), border-color var(--duration-fast) var(--ease-default), color var(--duration-fast) var(--ease-default), box-shadow var(--duration-fast) var(--ease-default); }
        .sc-panel .btn:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: 2px; box-shadow: none; }
        .sc-action-item { display: flex; flex-direction: column; align-items: flex-start; }
        .sc-action-item .sc-hint { max-width: 22rem; }

        .sc-view {
            margin-top: var(--space-3);
            padding: var(--space-3);
            max-width: 76ch;
            border: 1px solid var(--color-border);
            border-left: 3px solid var(--color-primary);
            border-radius: var(--radius-md);
            background: var(--color-bg-subtle);
        }
        .sc-view[data-sc-tone="danger"] { border-left-color: var(--color-danger); }
        .sc-view[data-sc-tone="warning"] { border-left-color: var(--color-warning); }
        .sc-view__title { margin-bottom: var(--space-1); font-size: var(--text-base); font-weight: var(--font-weight-semibold); color: var(--color-text); }
        .sc-view__lead { margin-bottom: var(--space-3); font-size: var(--text-sm); line-height: var(--leading-normal); color: var(--color-text-muted); }
        .sc-view__lead code { font-family: var(--font-mono); font-size: var(--text-sm); color: var(--color-text); }
        .sc-view__field { margin-bottom: var(--space-2); }
        .sc-view__footer { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: var(--space-2); margin-top: var(--space-3); }
        .sc-confirm__row { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
        .sc-confirm__row .form-control { max-width: 28rem; font-family: var(--font-mono); }

        .sc-creds__row { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
        .sc-creds__value { letter-spacing: 0.15em; }
        .sc-feedback { display: flex; align-items: flex-start; gap: var(--space-2); margin-top: var(--space-3); padding: var(--space-2) var(--space-3); border: 1px solid transparent; border-radius: var(--radius-md); font-size: var(--text-sm); line-height: var(--leading-normal); color: var(--color-text); }
        .sc-feedback[data-kind="error"] { background: var(--color-danger-subtle); border-color: color-mix(in srgb, var(--color-danger) 35%, transparent); }
        .sc-feedback[data-kind="warning"] { background: var(--color-warning-subtle); border-color: color-mix(in srgb, var(--color-warning) 35%, transparent); }
        .sc-feedback[data-kind="success"] { background: var(--color-success-subtle); border-color: color-mix(in srgb, var(--color-success) 35%, transparent); }
        .sc-feedback[data-kind="info"] { background: var(--color-info-subtle); border-color: color-mix(in srgb, var(--color-info) 35%, transparent); }

        .sc-unavailable { margin-top: var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-bg-subtle); }
        .sc-unavailable > summary { padding: var(--space-2) var(--space-3); font-size: var(--text-sm); font-weight: var(--font-weight-medium); color: var(--color-text-muted); cursor: pointer; }
        .sc-unavailable > summary:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: -2px; }
        .sc-unavailable-list { display: grid; gap: var(--space-2); padding: 0 var(--space-3) var(--space-3); }
        .sc-unavailable-item { padding-top: var(--space-2); border-top: 1px solid var(--color-border); }
        .sc-unavailable-item .sc-hint { margin-top: var(--space-1); }

        {{-- Flat, text-and-buttons action pane. Page scroll only: no inner
             height cap, no nested card chrome. Every override is scoped to the
             rail wrapper so the same partial keeps its original layout elsewhere. --}}
        .mh-service-console > .card-header .card-title {
            margin: 0;
            font-size: var(--text-xs);
            font-weight: var(--font-weight-semibold);
            letter-spacing: var(--tracking-wide);
            text-transform: uppercase;
            color: var(--color-text-muted);
        }
        .mh-service-console > .card-body { padding: var(--space-4); }

        .mh-service-console .sc-panel { padding: 0; margin-bottom: 0; border: 0; background: transparent; }
        .mh-service-console .sc-panel > .card { border: 0; box-shadow: none; background: transparent; }
        .mh-service-console .sc-panel > .card.mt-3 { margin-top: 0 !important; }
        .mh-service-console .sc-panel > .card > .card-header,
        .mh-service-console .sc-panel > .sc-danger-card > .card-header { display: none; }
        .mh-service-console .sc-panel > .card > .card-body { padding: 0; }
        .mh-service-console .sc-panel .card-title {
            margin: 0;
            font-size: var(--text-xs);
            font-weight: var(--font-weight-semibold);
            line-height: var(--leading-tight);
            letter-spacing: var(--tracking-wide);
            text-transform: uppercase;
            color: var(--color-text-muted);
        }

        /* State: one wrapped line of badges + pill; the four-cell grid is
           redundant here, so it is hidden with its markup left intact. */
        .mh-service-console .sc-state-grid { display: none; }
        .mh-service-console .sc-panel__head { gap: var(--space-1) var(--space-2); font-size: var(--text-xs); }
        .mh-service-console .sc-panel__head .badge { font-size: var(--text-xs); }
        .mh-service-console .sc-state-pill { white-space: nowrap; }
        .mh-service-console .sc-progress { margin-top: var(--space-2); padding: var(--space-2); }
        .mh-service-console .sc-panel .alert {
            margin-top: var(--space-2);
            padding: 0;
            border: 0;
            background: transparent;
            font-size: var(--text-xs);
            line-height: var(--leading-normal);
        }

        /* Compact, uniform action rows; decorative eyebrows and reasons live
           only in the DOM / title attributes. */
        .mh-service-console .sc-actions { display: block; margin-top: var(--space-2); padding-top: 0; border-top: 0; }
        .mh-service-console .sc-actions__group { display: block; }
        .mh-service-console .sc-actions__group + .sc-actions__group { margin-top: var(--space-2); }
        .mh-service-console .sc-actions__label,
        .mh-service-console .sc-hint,
        .mh-service-console .sc-view__lead,
        .mh-service-console .sc-unavailable { display: none; }
        .mh-service-console .sc-panel > .card .btn {
            display: block;
            width: 100%;
            margin: 0 0 var(--space-1);
            text-align: left;
            white-space: normal;
            border-radius: var(--radius-sm);
            background: transparent;
            border-color: var(--color-border);
            color: var(--color-text);
            font-weight: var(--font-weight-medium);
        }
        /* Inline password affordances keep their labels; only the action rows
           above stay stacked and full-width. */
        .mh-service-console .sc-panel .input-group > .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: auto;
            margin: 0;
            padding: var(--space-1) var(--space-2);
            white-space: nowrap;
            text-align: center;
            border-radius: var(--radius-sm);
            font-size: var(--text-xs);
        }
        .mh-service-console .sc-panel > .card .btn:hover { background: var(--color-bg-subtle); }
        .mh-service-console .sc-panel .btn:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: 1px; box-shadow: none; }
        .mh-service-console .sc-panel > .card .btn-danger {
            background: var(--color-danger-subtle);
            border-color: color-mix(in srgb, var(--color-danger) 35%, var(--color-border));
            color: var(--color-danger);
        }
        .mh-service-console .sc-panel > .card .btn-danger:hover { color: var(--color-danger); }

        /* Inline confirm / credential views: narrow, no card padding. */
        .mh-service-console .sc-view { margin-top: var(--space-2); padding: 0; border: 0; border-radius: 0; background: transparent; }
        .mh-service-console .sc-view__footer { margin-top: var(--space-2); }
        .mh-service-console .sc-confirm__row .form-control { max-width: none; }

        /* Stacked, compact forms; sub-headings and the move explanation stay
           in the HTML but are not rendered in the rail. */
        .mh-service-console .row > [class*="col-"] { flex: 0 0 100%; max-width: 100%; }
        .mh-service-console .sc-panel [class*="col-"] > .border { padding: 0 !important; border: 0 !important; }
        .mh-service-console .sc-panel .form-label { margin-bottom: var(--space-1); font-size: var(--text-xs); color: var(--color-text-muted); }
        .mh-service-console .sc-panel .form-select,
        .mh-service-console .sc-panel .form-control { font-size: var(--text-xs); }
        .mh-service-console .sc-panel h6 {
            display: none;
            margin: 0 0 var(--space-1);
            font-size: var(--text-xs);
            font-weight: var(--font-weight-semibold);
            line-height: var(--leading-tight);
            letter-spacing: var(--tracking-wide);
            text-transform: uppercase;
        }
        .mh-service-console .sc-panel h6.text-muted,
        .mh-service-console .sc-panel h6.text-warning,
        .mh-service-console .sc-panel h6.text-info,
        .mh-service-console .sc-panel h6.text-secondary,
        .mh-service-console .sc-panel h6.text-muted + p { display: none; }
        /* The panel password section is the exception: a visible label and one
           short helper line, staying compact in the flat container. */
        .mh-service-console .sc-panel h6.sc-pw-heading { display: block; color: var(--color-text); }
        .mh-service-console .sc-panel .sc-pw-help {
            display: block;
            margin: 0 0 var(--space-2);
            font-size: var(--text-xs);
            line-height: var(--leading-normal);
            color: var(--color-text-muted);
        }
        .mh-service-console .sc-panel .sc-pw-status {
            display: block;
            margin-bottom: var(--space-1);
            font-size: var(--text-xs);
            color: var(--color-success);
        }
        .mh-service-console .sc-panel .sc-pw-status:empty { display: none; }
        .mh-service-console .sc-panel .form-check { margin-bottom: var(--space-2); }
        .mh-service-console .sc-panel .form-check-label { font-size: var(--text-xs); color: var(--color-text-muted); }
        .mh-service-console .sc-danger-card { border: 0; }
        .mh-service-console .sc-danger-card > .card-header { padding: 0 0 var(--space-1); background: transparent; border: 0; }
        .mh-service-console .sc-danger-card > .card-header .card-title,
        .mh-service-console .sc-danger-card > .card-header .card-title .bi { color: var(--color-danger); }
        .mh-service-console .sc-danger-card .card-body > .d-flex { display: block; }

        @media (prefers-reduced-motion: reduce) {
            .sc-panel *, .sc-panel *::before, .sc-panel *::after { transition: none !important; animation: none !important; }
        }
    </style>
@endonce

<div class="sc-panel"
     data-service-controls
     @if ($scAction['running'] ?? false)
         data-sc-polling="true"
     @endif
     data-status-url="{{ route('admin.hosting.vm-status', $hostingAccount) }}"
     data-action-url="{{ route('admin.hosting.module-action', $hostingAccount) }}"
     data-credentials-url="{{ route('admin.hosting.vm-credentials', $hostingAccount) }}"
     data-module-slug="{{ $scSlug }}"
     data-confirm-expected="{{ $hostingAccount->host_domain }}">

    {{-- 1 — State ------------------------------------------------------- --}}
    <x-adminlte-card icon="bi bi-info-circle" title="State">
        <div class="sc-panel__head">
            @if ($scService !== null)
                <strong>Service #{{ $scService['id'] }}</strong>
                <x-adminlte.partials.status-badge :status="$scService['status']" />
                <x-adminlte.partials.status-badge :status="$scService['provision_status']" />
                @if (! empty($scService['server_name']))
                    <span class="text-muted small">on {{ $scService['server_name'] }}</span>
                @endif
            @else
                <x-adminlte.partials.empty-state size="sm" icon="bi bi-box" title="No linked Service Instance."
                                                 message="Status, move and lifecycle controls become available when a Service Instance is linked to this account's order." />
            @endif
            @if ($scCapabilities['vm_state'] ?? false)
                <span class="badge text-bg-secondary sc-state-pill"
                      data-sc-state-pill
                      data-state="{{ $scVm['state'] ?? '' }}"
                      @if (! empty($scVm['probe_error'])) title="{{ $scVm['probe_error'] }}" @endif>{{ $scVm['label'] ?? 'Unknown' }}</span>
            @endif
        </div>

        <div class="sc-state-grid">
            <div class="sc-state-item">
                <span class="sc-state-item__label">Service</span>
                <span class="sc-state-item__value">{{ $scService['id'] ?? '—' }}</span>
            </div>
            <div class="sc-state-item">
                <span class="sc-state-item__label">Status</span>
                <span class="sc-state-item__value">{{ $scService['status'] ?? '—' }}</span>
            </div>
            <div class="sc-state-item">
                <span class="sc-state-item__label">Provision status</span>
                <span class="sc-state-item__value">{{ $scService['provision_status'] ?? '—' }}</span>
            </div>
            <div class="sc-state-item">
                <span class="sc-state-item__label">Server</span>
                <span class="sc-state-item__value">{{ $scService['server_name'] ?? '—' }}</span>
            </div>
        </div>

        <div class="sc-progress" data-sc-progress @if (! ($scAction['running'] ?? false)) hidden @endif>
            <div class="sc-progress__head">
                <span class="sc-progress__label" data-sc-progress-label>{{ $scAction['stage_label'] ?? '' }}</span>
                <span class="sc-progress__elapsed" data-sc-progress-elapsed>{{ $scAction['elapsed'] ?? 0 }}s</span>
            </div>
            <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100"
                 aria-valuenow="{{ (int) ($scAction['progress'] ?? 0) }}">
                <div class="progress-bar" data-sc-progress-bar style="width: {{ (int) ($scAction['progress'] ?? 0) }}%"></div>
            </div>
            <p class="sc-progress__message" data-sc-progress-message>{{ $scAction['message'] ?? '' }}</p>
        </div>

        @php
            $scActionError = is_string($scAction['error'] ?? null) && trim($scAction['error']) !== ''
                ? trim($scAction['error'])
                : null;
            $scNoticeText = $scNotice['text'] ?? null;
            $scNoticeParts = [];
            if (! empty($scNoticeText)) {
                $scNoticeParts[] = $scNoticeText;
            }
            if ($scActionError !== null && ! str_contains((string) $scNoticeText, $scActionError)) {
                $scNoticeParts[] = $scActionError;
            }
            $scNoticeRender = implode(' ', $scNoticeParts);
            $scNoticeSeverity = in_array($scNotice['severity'] ?? null, ['primary', 'secondary', 'success', 'info', 'warning', 'danger', 'light', 'dark'], true)
                ? $scNotice['severity']
                : ($scActionError !== null ? 'danger' : 'info');
        @endphp
        @php
            // With no service the empty state already says it all; keep only
            // notices that report a real problem.
            $scShowNotice = $scNoticeRender !== ''
                && ($scService !== null || in_array($scNoticeSeverity, ['danger', 'warning'], true));
        @endphp
        @if ($scShowNotice)
            <div class="alert alert-{{ $scNoticeSeverity }} py-2 px-3 mb-0 mt-3"
                 data-sc-notice data-severity="{{ $scNoticeSeverity }}" role="status">
                <i class="bi bi-info-circle me-1" aria-hidden="true"></i>{{ $scNoticeRender }}
            </div>
        @else
            <div class="alert alert-info py-2 px-3 mb-0 mt-3" data-sc-notice data-severity="info" role="status" hidden></div>
        @endif

        <div class="sc-feedback" data-sc-feedback data-kind="info" role="status" aria-live="polite" hidden></div>

        {{-- Verbatim from edit.blade.php: status + move forms — --}}
        @if ($scService !== null)
            @can('hosting.edit')
                <div class="row g-3 mt-1">
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('admin.hosting.service-status', $hostingAccount) }}">
                            @csrf
                            @method('PUT')
                            <h6 class="text-muted mb-2"><i class="bi bi-sliders me-1"></i> Manual status</h6>
                            <x-adminlte-select name="status" label="Status">
                                @foreach (['active', 'suspended', 'cancelled', 'terminated', 'pending'] as $serviceStatus)
                                    <option value="{{ $serviceStatus }}" @selected(old('status', $serviceInstance->status) === $serviceStatus)>{{ ucfirst($serviceStatus) }}</option>
                                @endforeach
                            </x-adminlte-select>
                            @error('status')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                            <x-adminlte-select name="provision_status" label="Provision status">
                                @foreach (\App\Models\ServiceInstance::PROVISION_STATUSES as $provisionStatus)
                                    <option value="{{ $provisionStatus }}" @selected(old('provision_status', $serviceInstance->provision_status) === $provisionStatus)>{{ ucfirst($provisionStatus) }}</option>
                                @endforeach
                            </x-adminlte-select>
                            @error('provision_status')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                            <button type="submit" class="btn btn-sm btn-primary">
                                <i class="bi bi-check2 me-1"></i> Update status
                            </button>
                        </form>
                    </div>
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('admin.hosting.move-server', $hostingAccount) }}">
                            @csrf
                            @method('PUT')
                            <h6 class="text-muted mb-2"><i class="bi bi-arrow-left-right me-1"></i> Move to another server</h6>
                            @if ($moveTargets->isEmpty())
                                <p class="text-muted small mb-2">No other active compatible server is available to move this service onto.</p>
                            @else
                                <x-adminlte-select name="server_id" label="Target server">
                                    @foreach ($moveTargets as $target)
                                        <option value="{{ $target->id }}" @selected((string) old('server_id') === (string) $target->id)>{{ $target->name }} ({{ $target->server_type }})</option>
                                    @endforeach
                                </x-adminlte-select>
                                @error('server_id')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" value="1"
                                           id="hosting-confirm-machine-handled" name="confirm_machine_handled"
                                           {{ old('confirm_machine_handled') ? 'checked' : '' }}>
                                    <label class="form-check-label small" for="hosting-confirm-machine-handled">
                                        Any existing machine has been migrated or destroyed. An unverifiable machine is treated as still present.
                                    </label>
                                </div>
                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-arrow-left-right me-1"></i> Move service
                                </button>
                            @endif
                        </form>
                    </div>
                </div>
            @else
                <p class="text-muted small mb-0 mt-3">You do not have permission to change this service.</p>
            @endcan
        @endif
    </x-adminlte-card>

    {{-- 2 — Machine actions --------------------------------------------- --}}
    @if (! ($controls['hasModule'] ?? false)
        || ($scCapabilities['vm_state'] ?? false)
        || ($scCapabilities['templates'] ?? false)
        || ($scCapabilities['console'] ?? false)
        || ! empty($scConsole['available']))
    <x-adminlte-card icon="bi bi-lightning" title="Machine actions" class="mt-3">
        @if (! ($controls['hasModule'] ?? false) || ($scEnabled === [] && $scUnavailable === []))
            <x-adminlte.partials.empty-state size="sm" icon="bi bi-hdd" title="No machine actions."
                                             message="No provisioning module is available for this service, so there are no machine actions to run." />
        @else
            <div class="sc-actions">
                <div class="sc-actions__group">
                    <span class="sc-actions__label">Machine</span>
                    @foreach ($scEnabled as $scEntry)
                        @php
                            $scVerb = $scEntry['verb'];
                            $scDisabled = ! empty($scEntry['reason']);
                            $scTone = in_array($scEntry['tone'] ?? null, $scTones, true) ? $scEntry['tone'] : 'secondary';
                            $scReason = $scDisabled ? $scEntry['reason'] : null;
                        @endphp
                        <div class="sc-action-item">
                            <button type="button" class="btn btn-sm btn-{{ $scTone }}"
                                    data-sc-action="{{ $scVerb }}"
                                    @if ($scReason) title="{{ $scReason }}" disabled aria-describedby="sc-hint-{{ $scVerb }}" @endif
                                    @if (in_array($scVerb, $scViewVerbs, true)) aria-expanded="false" aria-controls="sc-view-{{ $scVerb }}" @endif>
                                <i class="bi {{ $scIcons[$scVerb] ?? 'bi-gear' }} me-1" aria-hidden="true"></i>{{ $scEntry['label'] }}
                            </button>
                            @if ($scReason)
                                <span class="sc-hint" id="sc-hint-{{ $scVerb }}"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>{{ $scReason }}</span>
                            @endif
                        </div>
                    @endforeach
                </div>

                @can('hosting.manage')
                    <div class="sc-actions__group">
                        <span class="sc-actions__label">Console</span>
                        @if (! empty($scConsole['available']) && ! empty($scConsole['route']))
                            @php
                                $scConsoleHref = $scConsole['route'];
                                if (! preg_match('#^(https?://|/)#', $scConsoleHref)) {
                                    $scConsoleHref = route($scConsoleHref, $hostingAccount);
                                }
                            @endphp
                            <a class="btn btn-sm btn-outline-primary" href="{{ $scConsoleHref }}" target="_blank" rel="noopener">
                                <i class="bi bi-terminal me-1" aria-hidden="true"></i> Open console
                            </a>
                        @else
                            @php $scConsoleReason = ($scConsole['reason'] ?? null) ?: 'A console is not available for this service.'; @endphp
                            <div class="sc-action-item">
                                <button type="button" class="btn btn-sm btn-outline-secondary" title="{{ $scConsoleReason }}" disabled aria-describedby="sc-hint-console">
                                    <i class="bi bi-terminal me-1" aria-hidden="true"></i> Open console
                                </button>
                                <span class="sc-hint" id="sc-hint-console"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>{{ $scConsoleReason }}</span>
                            </div>
                        @endif
                    </div>
                @endcan
            </div>

            {{-- Create carries its own template selector; the other POST verbs
                 are submitted through hidden forms keyed by data-sc-form-action. --}}
            @if (isset($scByVerb['create']))
                @php $scCreate = $scByVerb['create']; @endphp
                <form method="POST" action="{{ $scCreate['route'] }}" class="sc-view" data-sc-form data-sc-form-action="create" hidden>
                    @csrf
                    <p class="sc-view__title"><i class="bi bi-plus-circle me-1" aria-hidden="true"></i>{{ $scCreate['label'] }}</p>
                    @foreach (($scCreate['fields'] ?? []) as $scField => $scValue)
                        @if ($scField !== ($scMachine['template_key'] ?? '__none__') && $scField !== 'start_after_create')
                            <input type="hidden" name="{{ $scField }}" value="{{ is_scalar($scValue) ? $scValue : '' }}">
                        @endif
                    @endforeach
                    @if (! empty($scMachine['templates']))
                        <div class="sc-view__field">
                            <label class="form-label small" for="sc-template">{{ $scMachine['template_label'] ?: 'Template' }}</label>
                            <select id="sc-template" class="form-select form-select-sm" name="{{ $scMachine['template_key'] }}">
                                @foreach ($scMachine['templates'] as $scTemplate)
                                    <option value="{{ $scTemplate['id'] }}" @selected(($scMachine['default_template'] ?? null) === $scTemplate['id'])>{{ $scTemplate['label'] }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        <div class="alert alert-info py-2 px-3 mb-0" role="status">No templates are available for this product on this server</div>
                    @endif
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" value="1" id="sc-start-after-create"
                               name="start_after_create" @checked($scMachine['start_after_create_default'] ?? false)>
                        <label class="form-check-label small" for="sc-start-after-create">Start the machine after it is created</label>
                    </div>
                    <div class="sc-view__footer">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-sc-view-cancel>Cancel</button>
                        <button type="submit" class="btn btn-sm btn-primary">Create</button>
                    </div>
                </form>
            @endif

            {{-- Simple POST verbs: a hidden form per verb, submitted by its trigger. --}}
            @foreach (['start', 'stop'] as $scSimpleVerb)
                @if (isset($scByVerb[$scSimpleVerb]))
                    @php $scEntry = $scByVerb[$scSimpleVerb]; @endphp
                    <form method="POST" action="{{ $scEntry['route'] }}" data-sc-form data-sc-form-action="{{ $scSimpleVerb }}" hidden>
                        @csrf
                        @if (($scEntry['method'] ?? 'POST') !== 'POST') @method($scEntry['method']) @endif
                        @foreach (($scEntry['fields'] ?? []) as $scField => $scValue)
                            <input type="hidden" name="{{ $scField }}" value="{{ is_scalar($scValue) ? $scValue : '' }}">
                        @endforeach
                    </form>
                @endif
            @endforeach

            {{-- Confirm / utility views: one at a time, closed by default. --}}
            @foreach ($scViewVerbs as $scViewVerb)
                @if (! isset($scByVerb[$scViewVerb])) @continue @endif
                @php
                    $scEntry = $scByVerb[$scViewVerb];
                    $scViewTone = in_array($scEntry['tone'] ?? null, ['danger', 'warning'], true) ? $scEntry['tone'] : 'primary';
                @endphp
                <div class="sc-view" id="sc-view-{{ $scViewVerb }}" data-sc-view="{{ $scViewVerb }}" data-sc-tone="{{ $scViewTone }}" hidden>
                    @if ($scViewVerb === 'credentials')
                        <p class="sc-view__title"><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>{{ $scEntry['label'] }}</p>
                        <p class="sc-view__lead">The password is fetched on reveal and is never stored in this page.</p>
                        <div class="sc-view__field">
                            <label class="form-label small" for="sc-creds-username">Username</label>
                            <input id="sc-creds-username" type="text" class="form-control form-control-sm" data-sc-creds-username
                                   value="{{ $scCreds['username'] ?? '' }}" readonly>
                        </div>
                        <div class="sc-view__field">
                            <label class="form-label small" for="sc-creds-password">Password</label>
                            <div class="input-group input-group-sm">
                                <input id="sc-creds-password" type="text" class="form-control sc-creds__value" data-sc-creds-password
                                       value="{{ ! empty($scCreds['stored']) ? '••••••••' : '' }}" readonly>
                                <button type="button" class="btn btn-outline-secondary"
                                        data-sc-creds-show @if (empty($scCreds['stored'])) title="No password is stored for this service." disabled @endif>Show</button>
                                <button type="button" class="btn btn-outline-secondary"
                                        data-sc-creds-copy @if (empty($scCreds['stored'])) title="No password is stored for this service." disabled @endif>Copy</button>
                            </div>
                        </div>
                        <div class="text-success small" data-sc-creds-feedback role="status" aria-live="polite" hidden></div>
                        <div class="text-danger small mt-1" data-sc-creds-error role="alert" hidden></div>
                        <div class="sc-view__footer">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-sc-view-cancel>Close</button>
                        </div>
                    @else
                        <form method="POST" action="{{ $scEntry['route'] }}" data-sc-form data-sc-form-action="{{ $scViewVerb }}">
                            @csrf
                            @if (($scEntry['method'] ?? 'POST') !== 'POST') @method($scEntry['method']) @endif
                            @foreach (($scEntry['fields'] ?? []) as $scField => $scValue)
                                <input type="hidden" name="{{ $scField }}" value="{{ is_scalar($scValue) ? $scValue : '' }}">
                            @endforeach
                            <p class="sc-view__title">{{ $scEntry['label'] }}</p>
                            @if (in_array($scViewVerb, ['restart', 'delete'], true))
                                <p class="sc-view__lead">Type <code>{{ $hostingAccount->host_domain }}</code> to confirm this action.</p>
                                <div class="sc-confirm__row">
                                    <input type="text" class="form-control form-control-sm" data-sc-confirm-input
                                           placeholder="{{ $hostingAccount->host_domain }}" aria-label="Type the Host/Domain to confirm"
                                           autocomplete="off" spellcheck="false">
                                    <span class="sc-hint mb-0">Matches the host name exactly.</span>
                                </div>
                            @else
                                <p class="sc-view__lead">This resets the guest administrator password on the machine, not the hosting panel password.</p>
                            @endif
                            <div class="sc-view__footer">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-sc-view-cancel>Cancel</button>
                                <button type="submit" class="btn btn-sm btn-{{ $scViewTone }}" data-sc-confirm-submit @if (in_array($scViewVerb, ['restart', 'delete'], true)) disabled @endif>{{ $scEntry['label'] }}</button>
                            </div>
                        </form>
                    @endif
                </div>
            @endforeach

            @if ($scUnavailable !== [])
                <details data-sc-unavailable class="sc-unavailable">
                    <summary>Show unavailable ({{ count($scUnavailable) }})</summary>
                    <div class="sc-unavailable-list">
                        @foreach ($scUnavailable as $scEntry)
                            <div class="sc-unavailable-item">
                                <button type="button" class="btn btn-sm btn-outline-secondary" disabled
                                        title="{{ $scEntry['reason'] ?? 'Not available for this service.' }}">
                                    <i class="bi {{ $scIcons[$scEntry['verb']] ?? 'bi-gear' }} me-1" aria-hidden="true"></i>{{ $scEntry['label'] }}
                                </button>
                                <span class="sc-hint"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>{{ $scEntry['reason'] ?? 'Not available for this service.' }}</span>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
        @endif
    </x-adminlte-card>
    @endif

    {{-- 3 — Account settings ------------------------------------------- --}}
    <x-adminlte-card icon="bi bi-person-gear" title="Account settings" class="mt-3">
        {{-- Verbatim from edit.blade.php:173-282, with explicit account/panel labels --}}
        <div class="row g-3">
            {{-- Direct browser access to the panel that owns this account --}}
            @php $scPanel = $scTools['panel'] ?? []; @endphp
            @if (! empty($scPanel['available']) && ! empty($scPanel['url']))
                <div class="col-md-6">
                    <div class="border rounded p-3 h-100">
                        <h6 class="text-primary"><i class="bi bi-box-arrow-up-right me-1"></i>{{ $scPanel['label'] ?? 'Control panel' }}</h6>
                        <p class="text-muted small mb-2">Open the panel to manage this account directly.</p>
                        <a class="btn btn-outline-primary btn-sm" href="{{ $scPanel['url'] }}" target="_blank" rel="noopener">
                            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open {{ $scPanel['label'] ?? 'panel' }}
                        </a>
                    </div>
                </div>
            @endif

            {{-- Restore (terminated) --}}
            @if (! empty($scSettings['restore']))
                @can('hosting.edit')
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100 border-warning">
                            <h6 class="text-warning"><i class="bi bi-arrow-counterclockwise me-1"></i> Restore account</h6>
                            <p class="text-muted small mb-2">
                                Reopens this service as <strong>pending</strong>. The remote account or VM was destroyed on termination and must be provisioned again afterwards.
                            </p>
                            <form method="POST" action="{{ route('admin.hosting.restore', $hostingAccount) }}"
                                  onsubmit="return confirm('Restore this terminated service? The remote resource is gone and must be re-provisioned.')">
                                @csrf
                                <button type="submit" class="btn btn-warning btn-sm">
                                    <i class="bi bi-arrow-counterclockwise me-1"></i> Restore
                                </button>
                            </form>
                        </div>
                    </div>
                @endcan
            @endif

            {{-- Activate (pending) — posts to hosting.suspend route --}}
            @if (! empty($scSettings['activate']))
                @can('hosting.suspend')
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100">
                            <h6 class="text-success"><i class="bi bi-check-circle me-1"></i> Activate account</h6>
                            <p class="text-muted small">Sets the account to <strong>active</strong>.</p>
                            <form method="POST" action="{{ route('admin.hosting.unsuspend', $hostingAccount) }}">
                                @csrf
                                <button type="submit" class="btn btn-success btn-sm">
                                    <i class="bi bi-check-lg me-1"></i> Activate
                                </button>
                            </form>
                        </div>
                    </div>
                @endcan
            @endif

            {{-- Account suspend (active) — posts to hosting.suspend route --}}
            @if (! empty($scSettings['suspend']))
                @can('hosting.suspend')
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100">
                            <h6 class="text-warning"><i class="bi bi-pause-circle me-1"></i> Account suspend</h6>
                            <form method="POST" action="{{ route('admin.hosting.suspend', $hostingAccount) }}">
                                @csrf
                                <div class="mb-2">
                                    <label class="visually-hidden" for="suspend-reason">Suspension reason</label>
                                    <textarea id="suspend-reason" name="reason" class="form-control form-control-sm" rows="2"
                                              placeholder="Suspension reason (optional)" aria-label="Suspension reason (optional)"></textarea>
                                </div>
                                <button type="submit" class="btn btn-warning btn-sm">
                                    <i class="bi bi-pause me-1"></i> Suspend
                                </button>
                            </form>
                        </div>
                    </div>
                @endcan
            @endif

            {{-- Reactivate (suspended) — posts to hosting.suspend route --}}
            @if (! empty($scSettings['unsuspend']))
                @can('hosting.suspend')
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100">
                            <h6 class="text-success"><i class="bi bi-play-circle me-1"></i> Reactivate account</h6>
                            @if ($hostingAccount->suspended_reason)
                                <p class="text-muted small">Suspension reason: {{ $hostingAccount->suspended_reason }}</p>
                            @endif
                            <form method="POST" action="{{ route('admin.hosting.unsuspend', $hostingAccount) }}">
                                @csrf
                                <button type="submit" class="btn btn-success btn-sm">
                                    <i class="bi bi-play me-1"></i> Reactivate
                                </button>
                            </form>
                        </div>
                    </div>
                @endcan
            @endif

            {{-- Change package (active | suspended) --}}
            @if (! empty($scSettings['change_package']))
                @can('hosting.edit')
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100">
                            <h6 class="text-info"><i class="bi bi-box-arrow-up me-1"></i> Change package</h6>
                            <p class="text-muted small">Current: <strong>{{ $hostingAccount->product?->name ?? 'none' }}</strong></p>
                            <form method="POST" action="{{ route('admin.hosting.change-package', $hostingAccount) }}">
                                @csrf
                                <div class="mb-2">
                                    <label class="visually-hidden" for="change-package">New package</label>
                                    <select id="change-package" name="product_id" class="form-select form-select-sm" required aria-label="New package">
                                        @foreach ($packages as $package)
                                            <option value="{{ $package->id }}" @selected($package->id === $hostingAccount->product_id)>
                                                {{ $package->name }} — {{ number_format($package->price, 2) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="btn btn-info btn-sm">
                                    <i class="bi bi-arrow-repeat me-1"></i> Change Package
                                </button>
                            </form>
                        </div>
                    </div>
                @endcan
            @endif

            {{-- Panel password (any non-terminated status) --}}
            @if (! empty($scSettings['change_password']))
                @can('hosting.edit')
                    <div class="col-md-6">
                        <div class="border rounded p-3 h-100">
                            <h6 class="text-secondary sc-pw-heading"><i class="bi bi-key me-1"></i> Panel password</h6>
                            <p class="sc-pw-help mb-0">Generate fills both fields. Use Show to check what you typed.</p>
                            <form method="POST" action="{{ route('admin.hosting.change-password', $hostingAccount) }}">
                                @csrf
                                <div class="mb-2">
                                    <label class="visually-hidden" for="new-panel-password">New panel password</label>
                                    <div class="input-group input-group-sm" data-password-field data-password-confirm="confirm-panel-password">
                                        <input type="password" id="new-panel-password" name="password" class="form-control form-control-sm"
                                               placeholder="New panel password" minlength="8" required aria-label="New panel password" data-password-input>
                                        <button type="button" class="btn btn-sm btn-outline-secondary sc-pw-btn" data-pw-generate
                                                aria-label="Generate password" title="Generate password"><i class="bi bi-magic me-1" aria-hidden="true"></i>Generate</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary sc-pw-btn" data-pw-copy
                                                aria-label="Copy password" title="Copy password"><i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary sc-pw-btn" data-pw-toggle
                                                aria-pressed="false" aria-label="Show password" title="Show password"><i class="bi bi-eye" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <div class="mb-2">
                                    <label class="visually-hidden" for="confirm-panel-password">Confirm new password</label>
                                    <div class="input-group input-group-sm" data-password-field data-password-confirm="new-panel-password">
                                        <input type="password" id="confirm-panel-password" name="password_confirmation" class="form-control form-control-sm"
                                               placeholder="Confirm new password" minlength="8" required aria-label="Confirm new password" data-password-input>
                                        <button type="button" class="btn btn-sm btn-outline-secondary sc-pw-btn" data-pw-toggle
                                                aria-pressed="false" aria-label="Show password" title="Show password"><i class="bi bi-eye" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <span class="sc-pw-status" role="status" aria-live="polite" data-pw-status></span>
                                <button type="submit" class="btn btn-outline-secondary btn-sm">
                                    <i class="bi bi-shield-lock me-1"></i> Change Password
                                </button>
                            </form>
                            <script>
                            (function () {
                              var root = document.currentScript.closest('[data-service-controls]');
                              var status = root && root.querySelector('[data-pw-status]');
                              if (status) root.addEventListener('password-field:generate', function (e) {
                                if (e.target.closest('[data-password-field]')) status.textContent = 'Generated — both fields filled. Copy it before saving.';
                              });
                            })();
                            </script>
                        </div>
                    </div>
                @endcan
            @endif
        </div>
    </x-adminlte-card>

    {{-- 4 — Danger zone ------------------------------------------------- --}}
    @if ($scService !== null)
        <x-adminlte-card icon="bi bi-exclamation-triangle" title="Danger zone" class="mt-3 sc-danger-card">
            @can('hosting.edit')
                <div class="d-flex flex-wrap gap-2">
                    @if (in_array($scService['provision_status'], ['failed', 'pending'], true) || $scService['status'] === 'pending')
                        <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#hosting-provision-service-modal">
                            <i class="bi bi-plus-circle me-1"></i> Retry provisioning
                        </button>
                    @endif
                    @if (! empty($scDanger['suspend']))
                        <button type="button" class="btn btn-sm btn-warning" data-bs-toggle="modal" data-bs-target="#hosting-suspend-service-modal">
                            <i class="bi bi-pause-circle me-1"></i> Suspend service
                        </button>
                    @endif
                    @if (! empty($scDanger['unsuspend']))
                        <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#hosting-unsuspend-service-modal">
                            <i class="bi bi-play-circle me-1"></i> Reactivate service
                        </button>
                    @endif
                    @if (! empty($scDanger['terminate']))
                        <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#hosting-terminate-service-modal">
                            <i class="bi bi-x-circle me-1"></i> Terminate service
                        </button>
                    @endif
                </div>
            @else
                <p class="text-muted small mb-0">You do not have permission to change this service.</p>
            @endcan
        </x-adminlte-card>

        {{-- Verbatim from edit.blade.php:391-436 — data-api modals only. --}}
        @can('hosting.edit')
            @if ($serviceInstance !== null)
                @if (in_array($serviceInstance->provision_status, ['failed', 'pending'], true) || $serviceInstance->status === 'pending')
                    <x-adminlte.partials.confirm-modal
                        id="hosting-provision-service-modal"
                        title="Retry provisioning"
                        message="Run the owning module's provision for this service again? Already-created resources are reused (idempotent)."
                        method="POST"
                        :action="route('admin.hosting.provision', $hostingAccount)"
                        confirm-label="Provision service"
                        confirm-theme="success"
                    />
                @endif
                @if ($serviceInstance->status === 'active')
                    <x-adminlte.partials.confirm-modal
                        id="hosting-suspend-service-modal"
                        title="Suspend service"
                        message="Suspend this service on the module first, then locally?"
                        method="POST"
                        :action="route('admin.hosting.service-suspend', $hostingAccount)"
                        confirm-label="Suspend service"
                        confirm-theme="warning"
                    />
                @endif
                @if ($serviceInstance->status === 'suspended')
                    <x-adminlte.partials.confirm-modal
                        id="hosting-unsuspend-service-modal"
                        title="Reactivate service"
                        message="Re-enable this service on the module first, then locally?"
                        method="POST"
                        :action="route('admin.hosting.service-unsuspend', $hostingAccount)"
                        confirm-label="Reactivate service"
                    />
                @endif
                @if ($serviceInstance->status !== 'terminated')
                    <x-adminlte.partials.confirm-modal
                        id="hosting-terminate-service-modal"
                        title="Terminate service"
                        message="Terminate this service on the module first, then locally? This cannot be undone."
                        method="POST"
                        :action="route('admin.hosting.terminate', $hostingAccount)"
                        confirm-label="Terminate service"
                    />
                @endif
            @endif
        @endcan
    @endif
</div>
