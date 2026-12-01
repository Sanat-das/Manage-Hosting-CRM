<div class="mb-3 {{ $fgroupClass }}">
    @isset($label)
        <label for="{{ $id }}" class="form-label">{{ $label }}</label>
    @endisset
    <input type="color"
           name="{{ $name }}"
           id="{{ $id }}"
           value="{{ $resolvedValue() }}"
           @if ($hasError()) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
           {{ $attributes->merge(['class' => 'form-control form-control-color'.($hasError() ? ' is-invalid' : '')]) }}>
    @if ($hasError())
        <div class="invalid-feedback d-block" id="{{ $id }}-error">{{ $errorMessage() }}</div>
    @endif
</div>
