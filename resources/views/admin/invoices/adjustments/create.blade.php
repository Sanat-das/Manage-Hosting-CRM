@extends('adminlte::page')

@php
    $dueAmount = max(0, (float) $invoice->total - (float) ($invoice->paid_amount ?? 0));
    $oldItems = old('items');
    $oldItems = is_array($oldItems) && $oldItems !== []
        ? array_values($oldItems)
        : [['description' => '', 'hsn_sac_code' => '', 'quantity' => 1, 'unit_price' => '']];
@endphp

@section('title', 'Credit/Debit Note: ' . $invoice->invoice_no)

@section('content_header')
    <x-ui.page-header title="Create credit/debit note" subtitle="Raise a note against {{ $invoice->invoice_no }}" :breadcrumbs="[
        ['label' => __('adminlte.home'), 'url' => url('/')],
        ['label' => 'Invoices', 'url' => route('admin.invoices.index')],
        ['label' => $invoice->invoice_no, 'url' => route('admin.invoices.show', $invoice)],
        ['label' => 'Create note', 'active' => true],
    ]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    {{-- The invoice the note is raised against --}}
    <x-adminlte-card>
        <div class="row g-3 small">
            <div class="col-md">
                <span class="text-muted d-block">Invoice</span>
                <span class="fw-semibold">{{ $invoice->invoice_no }}</span>
            </div>
            <div class="col-md">
                <span class="text-muted d-block">Customer</span>
                <span class="fw-semibold">{{ $invoice->billing_name ?: ($invoice->customer?->full_name ?? '—') }}</span>
            </div>
            <div class="col-md">
                <span class="text-muted d-block">Total</span>
                <span class="fw-semibold">₹{{ number_format((float) $invoice->total, 2) }}</span>
            </div>
            <div class="col-md">
                <span class="text-muted d-block">Paid</span>
                <span class="fw-semibold text-success">₹{{ number_format((float) ($invoice->paid_amount ?? 0), 2) }}</span>
            </div>
            <div class="col-md">
                <span class="text-muted d-block">Due</span>
                <span class="fw-semibold {{ $dueAmount > 0 ? 'text-danger' : 'text-success' }}">₹{{ number_format($dueAmount, 2) }}</span>
            </div>
        </div>
    </x-adminlte-card>

    <x-adminlte-alert theme="info">
        <strong>A credit note</strong> reduces this invoice's receivable first; any excess is credited to the customer's wallet.
        <strong>A debit note</strong> creates a linked supplementary invoice for the extra amount.
    </x-adminlte-alert>

    <x-adminlte.partials.form-card icon="bi bi-journal-text" title="New note for {{ $invoice->invoice_no }}"
        :action="route('admin.invoices.adjustments.store', $invoice)" submit-label="Create note"
        :cancel-url="route('admin.invoices.show', $invoice)">
        <div class="row">
            <div class="col-md-4">
                <x-adminlte-select name="type" label="Type" required>
                    <option value="credit" @selected(old('type', 'credit') === 'credit')>Credit note</option>
                    <option value="debit" @selected(old('type') === 'debit')>Debit note</option>
                </x-adminlte-select>
            </div>
            <div class="col-md-4">
                <x-adminlte-input name="adjustment_date" type="date" label="Adjustment date" value="{{ old('adjustment_date', now()->toDateString()) }}" />
            </div>
            <div class="col-md-4">
                {{-- The subtotal is shown, not posted: the server computes the
                     GST and the note totals from the lines. --}}
                <label for="subtotal" class="form-label">Subtotal (GST computed on save)</label>
                <input type="text" id="subtotal" class="form-control" value="0.00" readonly>
            </div>
        </div>
        <x-adminlte-textarea name="reason" label="Reason" rows="2" placeholder="Why is this note being raised?">{{ old('reason') }}</x-adminlte-textarea>

        <h5 class="mt-3">Line Items</h5>
        <div id="line-items">
            @foreach ($oldItems as $i => $item)
                <div class="row g-2 mb-2 line-item">
                    <div class="col-md-4"><input type="text" name="items[{{ $i }}][description]" class="form-control form-control-sm" value="{{ $item['description'] ?? '' }}" placeholder="Description" aria-label="Line item description" required></div>
                    <div class="col-md-2"><input type="text" name="items[{{ $i }}][hsn_sac_code]" class="form-control form-control-sm" value="{{ $item['hsn_sac_code'] ?? '' }}" placeholder="HSN/SAC" aria-label="Line item HSN/SAC"></div>
                    <div class="col-md-2"><input type="number" name="items[{{ $i }}][quantity]" class="form-control form-control-sm" value="{{ $item['quantity'] ?? 1 }}" min="1" aria-label="Line item quantity" required></div>
                    <div class="col-md-2"><input type="number" name="items[{{ $i }}][unit_price]" class="form-control form-control-sm" step="0.01" min="0" value="{{ $item['unit_price'] ?? '' }}" placeholder="Unit price" aria-label="Line item unit price" required></div>
                    <div class="col-md-2"><button type="button" class="btn btn-sm btn-outline-danger remove-item" aria-label="Remove line item"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
                </div>
            @endforeach
        </div>
        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="add-item"><i class="bi bi-plus-lg me-1"></i> Add Line</button>
    </x-adminlte.partials.form-card>

    @push('js')
    <script>
        let idx = {{ count($oldItems) }};

        // The subtotal is a read-only mirror of the line items; the server
        // computes the GST and the note totals when the form is saved.
        function recalcSubtotal() {
            let sum = 0;
            document.querySelectorAll('#line-items .line-item').forEach(function (row) {
                const qty = parseFloat(row.querySelector('input[name*="quantity"]')?.value) || 0;
                const price = parseFloat(row.querySelector('input[name*="unit_price"]')?.value) || 0;
                sum += qty * price;
            });
            const field = document.getElementById('subtotal');
            if (field) { field.value = sum.toFixed(2); }
        }

        document.getElementById('add-item').addEventListener('click', function() {
            const html = `<div class="row g-2 mb-2 line-item">
                <div class="col-md-4"><input type="text" name="items[${idx}][description]" class="form-control form-control-sm" placeholder="Description" aria-label="Line item description" required></div>
                <div class="col-md-2"><input type="text" name="items[${idx}][hsn_sac_code]" class="form-control form-control-sm" placeholder="HSN/SAC" aria-label="Line item HSN/SAC"></div>
                <div class="col-md-2"><input type="number" name="items[${idx}][quantity]" class="form-control form-control-sm" value="1" min="1" aria-label="Line item quantity" required></div>
                <div class="col-md-2"><input type="number" name="items[${idx}][unit_price]" class="form-control form-control-sm" step="0.01" min="0" placeholder="Unit price" aria-label="Line item unit price" required></div>
                <div class="col-md-2"><button type="button" class="btn btn-sm btn-outline-danger remove-item" aria-label="Remove line item"><i class="bi bi-trash"></i></button></div>
            </div>`;
            document.getElementById('line-items').insertAdjacentHTML('beforeend', html);
            idx++;
            recalcSubtotal();
        });
        document.getElementById('line-items').addEventListener('click', function(e) {
            if (e.target.closest('.remove-item')) {
                e.target.closest('.line-item').remove();
                recalcSubtotal();
            }
        });
        document.getElementById('line-items').addEventListener('input', recalcSubtotal);
        recalcSubtotal();
    </script>
    @endpush
@stop
