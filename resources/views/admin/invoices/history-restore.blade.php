@extends('adminlte::page')

@php
    $blockers = $preview['blockers'];
    $amountsBlocked = array_key_exists('amounts', $blockers);
    $isLatest = array_key_exists('version', $blockers);

    $changeTypeThemes = [
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_CREATED => 'success',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_EDITED => 'primary',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_STATUS_CHANGED => 'info',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_PAYMENT_RECORDED => 'warning',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_REFUNDED => 'danger',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_RESTORED => 'dark',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_BASELINE => 'secondary',
    ];

    $formatValue = function ($value): array {
        if ($value === null || $value === '') {
            return ['text' => '—', 'pre' => false];
        }

        if (is_bool($value)) {
            return ['text' => $value ? 'true' : 'false', 'pre' => false];
        }

        if (is_array($value)) {
            return ['text' => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 'pre' => true];
        }

        $text = (string) $value;

        return ['text' => $text, 'pre' => strlen($text) > 60 || str_contains($text, "\n")];
    };

    $fieldLabel = fn (string $field): string => ucfirst(str_replace('_', ' ', $field));
@endphp

@section('title', 'Restore · '.$invoice->invoice_no)

@section('content_header')
    <x-ui.page-header
        title="Restore version {{ $preview['target_version'] }}"
        :subtitle="$invoice->invoice_no.' · '.($invoice->billing_name ?: ($invoice->customer?->full_name ?? 'No customer'))"
        :breadcrumbs="[
            ['label' => __('adminlte.home'), 'url' => url('/')],
            ['label' => 'Invoices', 'url' => route('admin.invoices.index')],
            ['label' => $invoice->invoice_no, 'url' => route('admin.invoices.show', $invoice)],
            ['label' => 'History', 'url' => route('admin.invoices.history', $invoice)],
            ['label' => 'Restore', 'active' => true],
        ]"
    >
        <x-slot:actions>
            <a href="{{ route('admin.invoices.history', $invoice) }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-clock-history me-1"></i> History
            </a>
            <a href="{{ route('admin.invoices.show', $invoice) }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-receipt me-1"></i> Invoice
            </a>
        </x-slot:actions>
    </x-ui.page-header>
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    <x-adminlte-alert theme="warning" icon="bi bi-exclamation-triangle-fill" title="History is never erased">
        Restoring applies this version to the invoice and records the result as a new version. Every version between it and now stays in the history.
    </x-adminlte-alert>

    @if ($preview['has_payments'])
        <x-adminlte-alert theme="info" icon="bi bi-cash-coin" title="This invoice has payments">
            Amount changes settle against the existing payments; payment rows are never deleted. Reducing the total releases the difference to the customer's credit, increasing it leaves the balance outstanding.
        </x-adminlte-alert>
    @endif

    @foreach ($blockers as $blocker)
        <x-adminlte-alert theme="danger" icon="bi bi-x-circle-fill">{{ $blocker }}</x-adminlte-alert>
    @endforeach

    <x-adminlte-card title="Restore target" icon="bi bi-clock-history">
        <div class="row g-3">
            <div class="col-sm-4">
                <span class="text-muted small d-block">Target version</span>
                <span class="fw-semibold">v{{ $preview['target_version'] }}</span>
            </div>
            <div class="col-sm-4">
                <span class="text-muted small d-block">Change</span>
                <span class="badge text-bg-{{ $changeTypeThemes[$preview['target_change_type']] ?? 'secondary' }}">
                    {{ ucfirst(str_replace('_', ' ', $preview['target_change_type'])) }}
                </span>
            </div>
            <div class="col-sm-4">
                <span class="text-muted small d-block">Recorded at</span>
                <span class="fw-semibold">{{ $preview['target_created_at'] ?? '—' }}</span>
            </div>
        </div>
    </x-adminlte-card>

    {{-- Document group --}}
    <x-adminlte-card title="Document fields" icon="bi bi-receipt">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width: 32%;">Field</th>
                        <th>Current (before)</th>
                        <th>Target (after)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($preview['document'] as $field => $change)
                        <tr>
                            <td>{{ $fieldLabel($field) }}</td>
                            @foreach ([$change['before'] ?? null, $change['after'] ?? null] as $value)
                                @php $formatted = $formatValue($value); @endphp
                                <td>
                                    @if ($formatted['pre'])
                                        <pre class="mb-0 small text-wrap">{{ $formatted['text'] }}</pre>
                                    @else
                                        {{ $formatted['text'] }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="text-center text-muted py-4">No document field changes.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-adminlte-card>

    {{-- Amount group: header fields --}}
    <x-adminlte-card title="Amount fields" icon="bi bi-percent">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width: 32%;">Field</th>
                        <th>Current (before)</th>
                        <th>Target (after)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($preview['amounts'] as $field => $change)
                        <tr>
                            <td>{{ $fieldLabel($field) }}</td>
                            @foreach ([$change['before'] ?? null, $change['after'] ?? null] as $value)
                                @php $formatted = $formatValue($value); @endphp
                                <td>
                                    @if ($formatted['pre'])
                                        <pre class="mb-0 small text-wrap">{{ $formatted['text'] }}</pre>
                                    @else
                                        {{ $formatted['text'] }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="text-center text-muted py-4">No amount field changes.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-adminlte-card>

    {{-- Amount group: line items, current beside target --}}
    <x-adminlte-card title="Line items" icon="bi bi-list-ul">
        @if ($preview['items']['changed'])
            <p class="text-muted small">The invoice's current lines and the lines stored in the target version differ.</p>
        @else
            <p class="text-muted small">The invoice's current lines already match the target version.</p>
        @endif

        <div class="row g-3">
            @foreach (['current' => 'Current (before)', 'target' => 'Target (after)'] as $key => $label)
                <div class="col-lg-6">
                    <h6 class="text-muted">{{ $label }}</h6>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Description</th>
                                    <th class="text-center">Qty</th>
                                    <th class="text-end">Unit price</th>
                                    <th>HSN</th>
                                    <th class="text-end">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($preview['items'][$key] as $line)
                                    <tr>
                                        <td>{{ $line['description'] !== '' ? $line['description'] : '—' }}</td>
                                        <td class="text-center">{{ $line['quantity'] }}</td>
                                        <td class="text-end text-nowrap">{{ number_format((float) $line['unit_price'], 2) }}</td>
                                        <td>{{ $line['hsn_sac_code'] ?? '—' }}</td>
                                        <td class="text-end text-nowrap">{{ number_format((float) $line['total'], 2) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-3">No line items.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </div>
    </x-adminlte-card>

    {{-- Apply form: hidden when there is nothing to restore (latest version) --}}
    @unless ($isLatest)
        <x-adminlte.partials.form-card
            icon="bi bi-arrow-counterclockwise"
            title="Apply this restore"
            :action="route('admin.invoices.history.restore', [$invoice, $version])"
            method="POST"
            submit-label="Restore as a new version"
            submit-icon="bi bi-arrow-counterclockwise"
            :cancel-url="route('admin.invoices.history', $invoice)"
            cancel-label="Cancel"
        >
            <div class="form-check mb-3">
                <input type="checkbox" name="restore_amounts" id="restore_amounts" value="1"
                       class="form-check-input"
                       @checked(old('restore_amounts'))
                       @if ($amountsBlocked) disabled @endif>
                <label class="form-check-label" for="restore_amounts">
                    Also restore amounts (discount, place of supply and line items)
                </label>
                @if ($amountsBlocked)
                    <div class="form-text text-danger">Amounts cannot be restored for this version.</div>
                @else
                    <div class="form-text">Leave unchecked to restore only the document fields.</div>
                @endif
            </div>

            <x-adminlte-textarea name="reason" label="Reason" rows="3" required placeholder="Why is this version being restored?"></x-adminlte-textarea>
        </x-adminlte.partials.form-card>
    @endunless
@stop
