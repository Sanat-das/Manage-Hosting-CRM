{{-- Why the provisioning module is unsatisfied and what the admin must do.
     Shared by the page-level alert (edit.blade.php) and the Options-tab alert
     (_options.blade.php) so both always name the same keys and the same fix. --}}
@php
    $missingKeys = $missingRequiredOptionKeys ?? [];
    $moduleSlug = trim((string) ($product->provisioning_module ?? ''));
@endphp
@if (! empty($missingKeys))
    <strong>Missing required options for {{ $moduleSlug }}:</strong>
    {{ implode(', ', \App\Services\Provisioning\ModuleRequiredOptions::labelledKeys($missingKeys)) }}.
    <span class="small">
        The module reads {{ count($missingKeys) === 1 ? 'this value' : 'these values' }} when it creates the remote service,
        and no attached option group provides {{ count($missingKeys) === 1 ? 'it' : 'them' }}.
        Create or attach an option group with {{ count($missingKeys) === 1 ? 'this key' : 'each key' }} on the Options tab,
        with a value for every billing cycle. Checkout refuses the order until the customer selects
        {{ count($missingKeys) === 1 ? 'a value' : 'each value' }}.
    </span>
@endif
