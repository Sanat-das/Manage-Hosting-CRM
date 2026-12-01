@extends('adminlte::page')

@section('title', 'Daily report preview')

@section('content_header')
    <x-ui.page-header title="Daily report preview" subtitle="Preview the generated daily HTML report without sending email" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')],['label' => 'Reports'],['label' => 'Daily report preview','active' => true]]" />
@stop

@section('content')
    <x-adminlte-card title="Report window">
        <form method="GET" action="{{ route('admin.reports.preview') }}" class="d-flex flex-wrap align-items-center gap-2">
            <label for="days">{{ __('Window (days)') }}</label>
            <select name="days" id="days" class="form-control w-auto">
                @foreach ([1, 7, 30] as $option)
                    <option value="{{ $option }}" @selected((int) request('days', 1) === $option)>{{ $option }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-arrow-clockwise me-1"></i> {{ __('Submit') }}</button>
        </form>
    </x-adminlte-card>

    <x-adminlte-card title="Generated email">
        <iframe srcdoc="{{ $html }}" sandbox="" width="100%" height="900" title="Report preview" class="border"></iframe>
    </x-adminlte-card>
@stop
