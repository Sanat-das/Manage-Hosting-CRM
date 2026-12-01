@extends('adminlte::page')

@section('title', 'Customer Report')

@section('content_header')
    <x-ui.page-header title="Customer Report" subtitle="Customer insights and distribution metrics" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Reports'],['label' => 'Customer Report','active' => true]]" />
@stop

@section('content')
    @can('reports.export')
        <div class="mb-3">
            <a href="{{ route('admin.reports.export', ['type' => 'customers', 'from' => $from ?? now()->startOfYear()->toDateString(), 'to' => $to ?? now()->toDateString()]) }}" class="btn btn-outline-success"><i class="bi bi-download me-1"></i> Export CSV</a>
        </div>
    @endcan

    <x-adminlte-card icon="bi bi-people" title="All Customers">
        <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Customer</th><th>Invoices</th><th>Tickets</th><th>Domains</th><th>Hosting</th></tr>
            </thead>
            <tbody>
                @forelse ($customers as $c)
                    <tr>
                        <td>
                            <a href="{{ route('admin.customers.show', $c) }}"><strong>{{ $c->full_name }}</strong></a>
                            <div class="text-muted small">{{ $c->user?->email }}</div>
                        </td>
                        <td>{{ $c->invoices_count }}</td>
                        <td>{{ $c->tickets_count }}</td>
                        <td>{{ $c->domains_count }}</td>
                        <td>{{ $c->hosting_accounts_count }}</td>
                    </tr>
                @empty
                    <x-ui.empty-table-row colSpan="5" title="No customers." />
                @endforelse
            </tbody>
        </table>
        </div>
        {{ $customers->links() }}
    </x-adminlte-card>
@stop

