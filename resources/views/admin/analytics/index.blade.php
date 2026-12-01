@extends('adminlte::page')

@section('title', 'Analytics')

@section('content_header')
    <x-ui.page-header title="Analytics" subtitle="Insights and usage trends" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Analytics','active' => true]]" />
@stop

@section('content')
    {{-- Summary cards --}}
    <div class="row mb-4">
        <div class="col-lg-3 col-6">
            <x-adminlte-small-box :title="'₹' . number_format($totalRevenue, 0)" text="Total Revenue"
                                  icon="bi bi-currency-rupee" theme="success" />
        </div>
        <div class="col-lg-3 col-6">
            <x-adminlte-small-box :title="$totalCustomers" text="Total Customers"
                                  icon="bi bi-people" theme="primary" />
        </div>
        <div class="col-lg-3 col-6">
            <x-adminlte-small-box :title="$totalTickets" text="Open Tickets"
                                  icon="bi bi-life-preserver" theme="warning" />
        </div>
        <div class="col-lg-3 col-6">
            <x-adminlte-small-box :title="$totalDomains" text="Active Domains"
                                  icon="bi bi-globe" theme="info" />
        </div>
    </div>

    <div class="row">
        {{-- Revenue chart --}}
        <div class="col-lg-8">
            <x-adminlte-card icon="bi bi-graph-up" title="Revenue (Last 12 Months)">
                <canvas id="revenueChart" role="img" aria-label="Bar chart of revenue for the last 12 months" style="height:240px"></canvas>
            </x-adminlte-card>
        </div>

        {{-- Hosting by status --}}
        <div class="col-lg-4">
            <x-adminlte-card icon="bi bi-pie-chart" title="Hosting Accounts">
                <canvas id="hostingChart" role="img" aria-label="Doughnut chart of hosting accounts by status" style="height:240px"></canvas>
            </x-adminlte-card>
        </div>
    </div>

    <div class="row">
        {{-- Tickets by priority --}}
        <div class="col-lg-6">
            <x-adminlte-card icon="bi bi-bar-chart" title="Open Tickets by Priority">
                <canvas id="ticketsChart" role="img" aria-label="Horizontal bar chart of open tickets by priority" style="height:200px"></canvas>
            </x-adminlte-card>
        </div>

        {{-- Domain status --}}
        <div class="col-lg-6">
            <x-adminlte-card icon="bi bi-globe2" title="Domain Status Distribution">
                <canvas id="domainsChart" role="img" aria-label="Pie chart of domain status distribution" style="height:200px"></canvas>
            </x-adminlte-card>
        </div>
    </div>

    {{-- Customer registrations --}}
    <div class="row">
        <div class="col-12">
            <x-adminlte-card icon="bi bi-people" title="Customer Registrations (Last 12 Months)">
                <canvas id="customersChart" role="img" aria-label="Line chart of customer registrations for the last 12 months" style="height:160px"></canvas>
            </x-adminlte-card>
        </div>
    </div>
@stop

@push('js')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // Chart.js arrives from the CDN above. Keep the instances in a registry so
    // a theme switch can repaint every chart with the shared --chart-* tokens.
    const charts = [];

    function palette() {
        const cs = getComputedStyle(document.documentElement);
        const tok = (...names) => {
            for (const name of names) {
                const value = (cs.getPropertyValue(name) || '').trim();
                if (value) return value;
            }
            return '';
        };
        return {
            primary: tok('--chart-primary', '--color-primary', '--bs-primary'),
            success: tok('--chart-success', '--color-success', '--bs-success'),
            info: tok('--chart-info', '--color-info', '--bs-info'),
            warning: tok('--chart-warning', '--color-warning', '--bs-warning'),
            danger: tok('--chart-danger', '--color-danger', '--bs-danger'),
            muted: tok('--chart-muted', '--bs-secondary-color', '--color-text-muted'),
            primarySubtle: tok('--color-primary-subtle', '--chart-primary'),
        };
    }

    const seriesColors = (p) => [p.primary, p.success, p.warning, p.danger, p.info, p.muted];

    function register(canvas, config, paint) {
        if (!canvas) return;
        const chart = new Chart(canvas, config);
        charts.push({ chart, paint });
    }

    const initial = palette();

    // Revenue chart
    const revenueData = @json($revenueByMonth);
    register(document.getElementById('revenueChart'), {
        type: 'bar',
        data: {
            labels: Object.keys(revenueData),
            datasets: [{
                label: 'Revenue',
                data: Object.values(revenueData),
                backgroundColor: initial.success,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true } }
        }
    }, (chart, p) => { chart.data.datasets[0].backgroundColor = p.success; });

    // Hosting by status (doughnut)
    const hostingData = @json($hostingByStatus);
    register(document.getElementById('hostingChart'), {
        type: 'doughnut',
        data: {
            labels: Object.keys(hostingData),
            datasets: [{ data: Object.values(hostingData), backgroundColor: seriesColors(initial) }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
    }, (chart, p) => { chart.data.datasets[0].backgroundColor = seriesColors(p); });

    // Tickets by priority (horizontal bar)
    const ticketsData = @json($ticketsByPriority);
    register(document.getElementById('ticketsChart'), {
        type: 'bar',
        data: {
            labels: Object.keys(ticketsData),
            datasets: [{ label: 'Tickets', data: Object.values(ticketsData), backgroundColor: [initial.info, initial.warning, initial.danger, initial.muted] }]
        },
        options: { responsive: true, maintainAspectRatio: false, indexAxis: 'y', plugins: { legend: { display: false } } }
    }, (chart, p) => { chart.data.datasets[0].backgroundColor = [p.info, p.warning, p.danger, p.muted]; });

    // Domain status (pie)
    const domainsData = @json($domainsByStatus);
    register(document.getElementById('domainsChart'), {
        type: 'pie',
        data: {
            labels: Object.keys(domainsData),
            datasets: [{ data: Object.values(domainsData), backgroundColor: seriesColors(initial) }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
    }, (chart, p) => { chart.data.datasets[0].backgroundColor = seriesColors(p); });

    // Customer registrations (line)
    const customerData = @json($customersByMonth);
    register(document.getElementById('customersChart'), {
        type: 'line',
        data: {
            labels: Object.keys(customerData),
            datasets: [{ label: 'New Customers', data: Object.values(customerData), borderColor: initial.primary, fill: true, backgroundColor: initial.primarySubtle }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    }, (chart, p) => {
        chart.data.datasets[0].borderColor = p.primary;
        chart.data.datasets[0].backgroundColor = p.primarySubtle;
    });

    document.addEventListener('adminlte:theme-changed', function () {
        const p = palette();
        charts.forEach(({ chart, paint }) => {
            paint(chart, p);
            chart.update('none');
        });
    });
});
</script>
@endpush

