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
@endphp

@section('title', 'History · '.$invoice->invoice_no)

@section('content_header')
    <x-ui.page-header
        title="Version History"
        :subtitle="$invoice->invoice_no.' · '.($invoice->billing_name ?: ($invoice->customer?->full_name ?? 'No customer'))"
        :breadcrumbs="[
            ['label' => __('adminlte.home'), 'url' => url('/')],
            ['label' => 'Invoices', 'url' => route('admin.invoices.index')],
            ['label' => $invoice->invoice_no, 'url' => route('admin.invoices.show', $invoice)],
            ['label' => 'History', 'active' => true],
        ]"
    >
        <x-slot:actions>
            <a href="{{ route('admin.invoices.show', $invoice) }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i> Back to invoice
            </a>
            <a href="{{ route('admin.invoices.history.export', $invoice) }}" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-download me-1"></i> Export CSV
            </a>
        </x-slot:actions>
    </x-ui.page-header>
@stop

@section('content')
    <x-adminlte.partials.metric-cards :items="[
        ['title' => (string) $summary['versions'], 'text' => 'Versions', 'icon' => 'bi bi-clock-history', 'theme' => 'primary'],
        ['title' => $summary['latest_at']?->format('M j, Y') ?? '—', 'text' => 'Latest change', 'icon' => 'bi bi-calendar-check', 'theme' => 'info'],
        ['title' => '₹'.number_format($summary['tax_impact'], 2), 'text' => 'Total tax impact', 'icon' => 'bi bi-percent', 'theme' => 'warning'],
        ['title' => '₹'.number_format($summary['payment_impact'], 2), 'text' => 'Total payment impact', 'icon' => 'bi bi-cash-coin', 'theme' => 'success'],
    ]" />

    <x-adminlte-card>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h6 class="text-muted mb-0">
                <i class="bi bi-clock-history me-1"></i> Recorded Versions
                <span class="badge text-bg-secondary ms-1">{{ $versions->total() }}</span>
            </h6>
            <span class="text-muted small"><i class="bi bi-shield-lock me-1"></i>Immutable record · entries are never edited or deleted</span>
        </div>

        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Version</th>
                        <th>Change type</th>
                        <th>Reason</th>
                        <th>Actor</th>
                        <th>Date</th>
                        <th class="text-end">Tax impact</th>
                        <th class="text-end">Payment impact</th>
                        <th class="text-end">Accounting impact</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($versions as $version)
                        <tr>
                            <td class="fw-semibold text-nowrap">v{{ $version->version }}</td>
                            <td>
                                <span class="badge text-bg-{{ $changeTypeThemes[$version->change_type] ?? 'secondary' }}">
                                    {{ ucfirst(str_replace('_', ' ', $version->change_type)) }}
                                </span>
                            </td>
                            <td class="text-muted">{{ $version->reason ?? '—' }}</td>
                            <td>{{ $version->actor?->name ?? 'System' }}</td>
                            <td class="text-muted text-nowrap">{{ $version->created_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td class="text-end text-nowrap {{ (float) $version->tax_impact < 0 ? 'text-danger' : '' }}">₹{{ number_format((float) $version->tax_impact, 2) }}</td>
                            <td class="text-end text-nowrap {{ (float) $version->payment_impact < 0 ? 'text-danger' : '' }}">₹{{ number_format((float) $version->payment_impact, 2) }}</td>
                            <td class="text-end text-nowrap {{ (float) $version->accounting_impact < 0 ? 'text-danger' : '' }}">₹{{ number_format((float) $version->accounting_impact, 2) }}</td>
                            <td class="text-end">
                                <div class="d-flex flex-wrap gap-1 justify-content-end">
                                    @if ($version->version > 1 && ! empty($version->changed_fields))
                                        <a href="{{ route('admin.invoices.history.compare', [$invoice, $version]) }}" class="btn btn-sm btn-outline-secondary">
                                            <i class="bi bi-arrow-left-right me-1"></i> Compare
                                        </a>
                                    @else
                                        <span class="text-muted small">Snapshot only</span>
                                    @endif
                                    @can('invoices.edit')
                                        @if ((int) $version->version !== (int) ($summary['latest_version'] ?? 0))
                                            <a href="{{ route('admin.invoices.history.restore.preview', [$invoice, $version]) }}" class="btn btn-sm btn-outline-dark">
                                                <i class="bi bi-arrow-counterclockwise me-1"></i> Restore
                                            </a>
                                        @endif
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <x-ui.empty-table-row
                            :col-span="9"
                            icon="bi bi-clock-history"
                            title="No versions recorded"
                            message="Version history appears here after the invoice is created, edited or paid."
                        />
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($versions->hasPages())
            <div class="mt-3">{{ $versions->links() }}</div>
        @endif
    </x-adminlte-card>
@stop
