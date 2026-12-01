<div class="mb-3 {{ $fgroupClass }}">
    @isset($label)
        <label for="{{ $id }}" class="form-label">{{ $label }}@if($attributes->get('required')) <span class="mh-required" aria-hidden="true">*</span><span class="required-indicator sr-only"> (required)</span>@endif</label>
    @endisset
    <input type="file"
           name="{{ $fieldName() }}"
           id="{{ $id }}"
           @if ($multiple) multiple @endif
           @if ($hasError()) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
           {{ $attributes->merge(['class' => 'form-control'.($hasError() ? ' is-invalid' : '')]) }}>
    @if ($hasError())
        <div class="invalid-feedback d-block" id="{{ $id }}-error">{{ $errorMessage() }}</div>
    @endif
</div>
