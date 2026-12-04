@extends('adminlte::page')

@section('title', 'Hosting Report')

@section('content_header')
    <x-ui.page-header title="Hosting Report" subtitle="Hosting services and utilization report" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Reports'],['label' => 'Hosting Report','active' => true]]" />
@stop

@section('content')
    <div class="row mb-4">
        <div class="col-md-6">
            <x-adminlte-card icon="bi bi-pie-chart" title="By Status">
                <table class="table table-sm mb-0">
                    @foreach ($byStatus as $s => $c)
                        <tr><td class="text-capitalize">{{ $s }}</td><td class="text-end fw-bold">{{ $c }}</td></tr>
                    @endforeach
                </table>
            </x-adminlte-card>
        </div>
    </div>

    <x-adminlte-card icon="bi bi-hdd-stack" title="All Hosting Accounts">
        <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Customer</th><th>Product</th><th>Domain</th><th>Server</th><th>Status</th></tr>
            </thead>
            <tbody>
                @forelse ($accounts as $a)
                    <tr>
                        <td>{{ $a->customer?->full_name ?? '—' }}</td>
                        <td>{{ $a->product?->name ?? '—' }}</td>
                        <td>{{ $a->host_domain ?? '—' }}</td>
                        <td class="text-muted">{{ $a->server?->name ?? '—' }}</td>
                        <td>
                            <x-adminlte.partials.status-badge :status="$a->status" />
                        </td>
                    </tr>
                @empty
                    <x-ui.empty-table-row colSpan="5" title="No accounts." />
                @endforelse
            </tbody>
        </table>
        </div>
        {{ $accounts->links() }}
    </x-adminlte-card>
@stop

