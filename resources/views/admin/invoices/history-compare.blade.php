@extends('adminlte::page')

@php
    $changeTypeThemes = [
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_CREATED => 'success',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_EDITED => 'primary',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_STATUS_CHANGED => 'info',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_PAYMENT_RECORDED => 'warning',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_REFUNDED => 'danger',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_RESTORED => 'dark',
        \App\Services\Billing\InvoiceVersionRecorder::TYPE_BASELINE => 'secondary',
    ];

    $groups = [
        'Invoice' => [],
        'Line items' => [],
    ];

    foreach (($version->changed_fields ?? []) as $path => $change) {
        $groups[str_starts_with((string) $path, 'items.') ? 'Line items' : 'Invoice'][$path] = $change;
    }

    $formatValue = function ($value): array {
        if ($value === null) {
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
@endphp

@section('title', 'Compare · '.$invoice->invoice_no)

@section('content_header')
    <x-ui.page-header
        title="Compare Versions"
        :subtitle="$invoice->invoice_no.' · '.($previous ? 'v'.$previous->version : 'Start').' → v'.$version->version"
        :breadcrumbs="[
            ['label' => __('adminlte.home'), 'url' => url('/')],
            ['label' => 'Invoices', 'url' => route('admin.invoices.index')],
            ['label' => $invoice->invoice_no, 'url' => route('admin.invoices.show', $invoice)],
            ['label' => 'History', 'url' => route('admin.invoices.history', $invoice)],
            ['label' => 'Compare', 'active' => true],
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
    <x-adminlte-card>
        <div class="row g-3">
            <div class="col-md-3">
                <span class="text-muted small d-block">Change</span>
                <span class="badge text-bg-{{ $changeTypeThemes[$version->change_type] ?? 'secondary' }}">
                    {{ ucfirst(str_replace('_', ' ', $version->change_type)) }}
                </span>
            </div>
            <div class="col-md-3">
                <span class="text-muted small d-block">Reason</span>
                <span class="fw-semibold">{{ $version->reason ?? '—' }}</span>
            </div>
            <div class="col-md-3">
                <span class="text-muted small d-block">Actor</span>
                <span class="fw-semibold">{{ $version->actor?->name ?? 'System' }}</span>
            </div>
            <div class="col-md-3">
                <span class="text-muted small d-block">Date</span>
                <span class="fw-semibold">{{ $version->created_at?->format('M j, Y H:i') ?? '—' }}</span>
            </div>
        </div>

        <hr class="my-3">

        <div class="row g-3">
            <div class="col-md-4">
                <div class="border rounded p-3 h-100">
                    <div class="text-muted small">Tax impact</div>
                    <div class="fs-6 fw-bold {{ (float) $version->tax_impact < 0 ? 'text-danger' : '' }}">₹{{ number_format((float) $version->tax_impact, 2) }}</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="border rounded p-3 h-100">
                    <div class="text-muted small">Payment impact</div>
                    <div class="fs-6 fw-bold {{ (float) $version->payment_impact < 0 ? 'text-danger' : '' }}">₹{{ number_format((float) $version->payment_impact, 2) }}</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="border rounded p-3 h-100">
                    <div class="text-muted small">Accounting impact</div>
                    <div class="fs-6 fw-bold {{ (float) $version->accounting_impact < 0 ? 'text-danger' : '' }}">₹{{ number_format((float) $version->accounting_impact, 2) }}</div>
                </div>
            </div>
        </div>
    </x-adminlte-card>

    @foreach ($groups as $label => $fields)
        @if ($fields !== [])
            <x-adminlte-card>
                <h6 class="text-muted mb-3">
                    <i class="bi {{ $label === 'Line items' ? 'bi-list-ul' : 'bi-receipt' }} me-1"></i>
                    {{ $label }}
                    <span class="badge text-bg-secondary ms-1">{{ count($fields) }}</span>
                </h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width: 32%;">Field</th>
                                <th>Before</th>
                                <th>After</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($fields as $path => $change)
                                <tr>
                                    <td><code class="small">{{ $path }}</code></td>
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
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-adminlte-card>
        @endif
    @endforeach

    @if (($version->changed_fields ?? []) === [])
        <x-adminlte-card>
            <div class="text-center py-4 border rounded bg-body-tertiary">
                <i class="bi bi-arrow-left-right text-muted" style="font-size: 1.5rem;"></i>
                <p class="text-muted mb-1 mt-2">No changed fields recorded for this version.</p>
                <p class="text-muted small mb-0">Created and baseline versions may not carry a field diff.</p>
            </div>
        </x-adminlte-card>
    @endif

    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('admin.invoices.history', $invoice) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-clock-history me-1"></i> Back to history
        </a>
        <a href="{{ route('admin.invoices.show', $invoice) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-receipt me-1"></i> View invoice
        </a>
    </div>
@stop
