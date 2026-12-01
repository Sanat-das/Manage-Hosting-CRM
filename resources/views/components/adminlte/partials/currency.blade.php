@props(['value' => 0, 'symbol' => '₹'])

<span {{ $attributes->merge(['class' => 'mh-currency']) }} style="white-space: nowrap;">{{ $symbol }}{{ number_format((float) $value, 2) }}</span>
