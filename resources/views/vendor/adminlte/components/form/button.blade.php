<button type="{{ $type }}" {{ $attributes->merge(['class' => $buttonClass()]) }}>
    @isset($icon)<i class="{{ $icon }} {{ ($label || trim($slot)) ? 'me-1' : '' }}" aria-hidden="true"></i>@endisset
    {{ $label }}{{ $slot }}
</button>
