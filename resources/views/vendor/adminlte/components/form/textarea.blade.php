<div class="mb-3 {{ $fgroupClass }}">
    @isset($label)
        <label for="{{ $id }}" class="form-label">{{ $label }}@if($attributes->get('required')) <span class="mh-required" aria-hidden="true">*</span><span class="required-indicator sr-only"> (required)</span>@endif</label>
    @endisset

    <textarea
        name="{{ $name }}"
        id="{{ $id }}"
        @if ($hasError()) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
        {{ $attributes->merge(['class' => 'form-control'.($hasError() ? ' is-invalid' : '')]) }}>{{ old($dotName(), $slot ?? '') }}</textarea>

    @if ($hasError())
        <div class="invalid-feedback d-block" id="{{ $id }}-error">{{ $errorMessage() }}</div>
    @endif
</div>
