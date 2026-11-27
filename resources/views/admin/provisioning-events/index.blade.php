@extends('adminlte::page')
@section('title', 'Provisioning Events')
@section('content_header')
    <x-ui.page-header title="Provisioning Events" subtitle="Overview and management of provisioning events" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Provisioning Events','active' => true]]" />
@stop
@section('content')
    <x-adminlte.partials.flash-alert />

    <x-adminlte.partials.datatable
        icon="bi bi-clock-history"
        title="All Events"
        status-field="event_status"
        :status-options="['pending' => 'Pending', 'running' => 'Running', 'completed' => 'Completed', 'failed' => 'Failed']"
        :status-value="$eventStatus"
        :columns="[
            ['label' => 'Date', 'sort' => 'created_at'],
            ['label' => 'Service', 'sort' => 'service'],
            ['label' => 'Type', 'sort' => 'event_type'],
            ['label' => 'Status', 'sort' => 'event_status'],
        ]"
        :pagination="$events"
    >
        <x-slot name="tools">
            <form method="GET" action="{{ url()->current() }}" class="d-inline-flex align-items-center gap-2">
                @if(request('event_status'))<input type="hidden" name="event_status" value="{{ request('event_status') }}">@endif
                @if(request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}">@endif
                @if(request('direction'))<input type="hidden" name="direction" value="{{ request('direction') }}">@endif
                <select name="event_type" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Filter by event type">
                    <option value="">All Types</option>
                    @foreach (['provision','suspend','terminate','renew','migrate','update'] as $t)
                        <option value="{{ $t }}" @selected(request('event_type') === $t)>{{ ucfirst($t) }}</option>
                    @endforeach
                </select>
            </form>
        </x-slot>

        @forelse ($events as $event)
            <tr>
                <td>{{ $event->created_at?->format('Y-m-d H:i') }}</td>
                <td>
                    @if ($event->service_instance_id)
                        @if (isset($serviceHostingAccountIds[$event->id]))
                            <a href="{{ route('admin.hosting.show', $serviceHostingAccountIds[$event->id]) }}">{{ $event->serviceInstance?->service_tag ?: '#'.$event->service_instance_id }}</a>
                        @else
                            <span>{{ $event->serviceInstance?->service_tag ?: '#'.$event->service_instance_id }}</span>
                        @endif
                    @elseif ($event->hosting_account_id)
                        <a href="{{ route('admin.hosting.show', $event->hosting_account_id) }}">HOST-{{ $event->hosting_account_id }}</a>
                    @else
                        <span class="text-muted">—</span>
                    @endif
                </td>
                <td><span class="badge text-bg-info">{{ $event->event_type }}</span></td>
                <td><x-adminlte.partials.status-badge :status="$event->event_status" /></td>
            </tr>
        @empty
            <x-ui.empty-table-row colSpan="4" title="No provisioning events found." />
        @endforelse
    </x-adminlte.partials.datatable>
@stop

