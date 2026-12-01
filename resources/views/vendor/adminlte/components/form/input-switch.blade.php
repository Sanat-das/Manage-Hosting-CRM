<div class="mb-3 {{ $fgroupClass }}">
    <div class="form-check form-switch">
        <input type="checkbox"
               name="{{ $name }}"
               id="{{ $id }}"
               value="{{ $value }}"
               @checked($isChecked())
               @if ($hasError()) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
               {{ $attributes->merge(['class' => 'form-check-input'.($hasError() ? ' is-invalid' : '')]) }}>
        @isset($label)
            <label class="form-check-label" for="{{ $id }}">{{ $label }}@if($attributes->get('required')) <span class="mh-required" aria-hidden="true">*</span><span class="required-indicator sr-only"> (required)</span>@endif</label>
        @endisset
        @if ($hasError())
            <div class="invalid-feedback d-block" id="{{ $id }}-error">{{ $errorMessage() }}</div>
        @endif
    </div>
</div>
