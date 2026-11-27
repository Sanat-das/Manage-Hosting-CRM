@extends('adminlte::page')

@section('title', 'Daily report preview')

@section('content_header')
    <x-ui.page-header title="Daily report preview" subtitle="Preview the generated daily HTML report without sending email" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Reports'],['label' => 'Daily report preview','active' => true]]" />
@stop

@section('content')
    <x-adminlte-card title="Report window">
        <form method="GET" action="{{ route('admin.reports.preview') }}" class="form-inline">
            <label for="days" class="me-2">{{ __('Window (days)') }}</label>
            <select name="days" id="days" class="form-control me-2">
                @foreach ([1, 7, 30] as $option)
                    <option value="{{ $option }}" @selected((int) request('days', 1) === $option)>{{ $option }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-primary"><i class="bi bi-arrow-clockwise me-1"></i> {{ __('Submit') }}</button>
        </form>
    </x-adminlte-card>

    <x-adminlte-card title="Generated email">
        <iframe srcdoc="{{ $html }}" sandbox="" width="100%" height="900" title="Report preview" style="border: 1px solid #dee2e6;"></iframe>
    </x-adminlte-card>
@stop
