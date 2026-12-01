@extends('adminlte::page')

@section('title', 'Revenue Report')

@section('content_header')
    <x-ui.page-header title="Revenue Report" subtitle="Revenue breakdown and financial trends" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Reports'],['label' => 'Revenue Report','active' => true]]" />
@stop

@section('content')
    <x-adminlte-card icon="bi bi-funnel" title="Filter">
        <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
            <x-adminlte-input name="from" type="date" label="From" value="{{ $from }}" />
            <x-adminlte-input name="to" type="date" label="To" value="{{ $to }}" />
            <button type="submit" class="btn btn-primary text-nowrap flex-shrink-0"><i class="bi bi-search me-1"></i> Filter</button>
            @can('reports.export')
                <a href="{{ route('admin.reports.export', ['type' => 'invoices', 'from' => $from, 'to' => $to]) }}" class="btn btn-outline-success"><i class="bi bi-download me-1"></i> Export CSV</a>
            @endcan
        </form>
    </x-adminlte-card>

    <x-adminlte-card icon="bi bi-currency-rupee" title="Paid Invoices">
        <div class="mb-3"><strong>Total: ₹{{ number_format($total, 2) }}</strong></div>
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Invoice #</th><th>Customer</th><th>Paid At</th><th class="text-end">Amount</th></tr>
            </thead>
            <tbody>
                @forelse ($invoices as $inv)
                    <tr>
                        <td><strong>{{ $inv->invoice_no }}</strong></td>
                        <td>{{ $inv->customer?->full_name ?? '—' }}</td>
                        <td class="text-muted">{{ $inv->paid_at?->format('M j, Y') }}</td>
                        <td class="text-end fw-bold">₹{{ number_format($inv->total, 2) }}</td>
                    </tr>
                @empty
                    <x-ui.empty-table-row colSpan="4" title="No invoices in this period." />
                @endforelse
            </tbody>
        </table>
        {{ $invoices->links() }}
    </x-adminlte-card>
@stop

