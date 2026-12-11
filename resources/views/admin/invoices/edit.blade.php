@extends('adminlte::page')

@section('title', 'Edit: ' . $invoice->invoice_no)

@section('content_header')
    <x-ui.page-header title="Edit Invoice" subtitle="Update invoice details and line items" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')], ['label' => 'Invoices', 'url' => route('admin.invoices.index')], ['label' => $invoice->invoice_no, 'active' => true]]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    @if (session('impact'))
        @php
            $impact = session('impact');
            $money = fn (float $value): string => '₹'.number_format($value, 2);
            $deltaMoney = fn (float $delta): string => round($delta, 2) === 0.0
                ? '₹0.00'
                : ($delta > 0 ? '+' : '-').'₹'.number_format(abs($delta), 2);
            $statusLabel = fn (string $status): string => \App\Models\Invoice::STATUS_LABELS[$status] ?? ucfirst($status);
            $tone = function (float $delta, string $kind): string {
                if (round($delta, 2) === 0.0) {
                    return 'text-muted';
                }

                return match ($kind) {
                    'due' => $delta > 0 ? 'text-danger' : 'text-success',
                    'credit' => $delta > 0 ? 'text-success' : 'text-danger',
                    default => 'text-body-secondary',
                };
            };
            $moneyRows = [
                ['label' => 'Total', 'before' => $money($impact['before']['total']), 'after' => $money($impact['after']['total']), 'change' => $deltaMoney($impact['delta']['total']), 'tone' => $tone($impact['delta']['total'], 'total')],
                ['label' => 'Tax', 'before' => $money($impact['before']['tax']), 'after' => $money($impact['after']['tax']), 'change' => $deltaMoney($impact['delta']['tax']), 'tone' => $tone($impact['delta']['tax'], 'tax')],
                ['label' => 'Paid', 'before' => $money($impact['before']['paid']), 'after' => $money($impact['after']['paid']), 'change' => $deltaMoney($impact['delta']['paid']), 'tone' => $tone($impact['delta']['paid'], 'paid')],
                ['label' => 'Due', 'before' => $money($impact['before']['due']), 'after' => $money($impact['after']['due']), 'change' => $deltaMoney($impact['delta']['due']), 'tone' => $tone($impact['delta']['due'], 'due')],
            ];
        @endphp
        <x-adminlte-card title="Impact preview - nothing saved yet" icon="bi bi-calculator">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead>
                        <tr>
                            <th>Field</th>
                            <th class="text-end">Before</th>
                            <th class="text-end">After</th>
                            <th class="text-end">Change</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($moneyRows as $row)
                            <tr>
                                <td>{{ $row['label'] }}</td>
                                <td class="text-end">{{ $row['before'] }}</td>
                                <td class="text-end">{{ $row['after'] }}</td>
                                <td class="text-end {{ $row['tone'] }}">{{ $row['change'] }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <td>Status</td>
                            <td class="text-end">{{ $statusLabel($impact['before']['status']) }}</td>
                            <td class="text-end">{{ $statusLabel($impact['after']['status']) }}</td>
                            <td class="text-end {{ $impact['before']['status'] === $impact['after']['status'] ? 'text-muted' : 'text-body-secondary' }}">
                                {{ $impact['before']['status'] === $impact['after']['status'] ? 'No change' : 'Changed' }}
                            </td>
                        </tr>
                        <tr>
                            <td>Customer credit</td>
                            <td class="text-end text-muted">-</td>
                            <td class="text-end">{{ $money($impact['after']['customer_credit']) }}</td>
                            <td class="text-end {{ $tone($impact['delta']['customer_credit'], 'credit') }}">{{ $deltaMoney($impact['delta']['customer_credit']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">Nothing has been saved. Review the numbers, then press Save Changes.</p>
        </x-adminlte-card>
    @endif

    @if (! $invoice->isFinanciallyEditable())
        <x-adminlte-alert theme="warning" dismissible>
            This invoice is void, cancelled or refunded — the line items, the customer and the discount are locked. You can still edit the status, the due date and the notes.
        </x-adminlte-alert>
    @endif

    @if ($invoice->isGstLocked())
        <x-adminlte-alert theme="warning" dismissible>
            This invoice has an IRN or is reported in GSTR-1, so its identity and tax fields are locked by statutory reporting. Cancel the IRN within its window, amend the return, or void and reissue the invoice. Status, due date, notes, payment terms, reference and remarks stay editable.
        </x-adminlte-alert>
    @endif

    @if (! $locked && $invoice->hasPayments())
        <x-adminlte-alert theme="info" dismissible>
            This invoice has payments. Reducing the total releases the difference to the customer's credit; increasing it leaves the balance outstanding. Existing payments are never deleted.
        </x-adminlte-alert>
    @endif

    @if ($lastEdit)
        <div class="small text-muted mb-2">Last edited by {{ $lastEdit }}</div>
    @endif

    <x-adminlte.partials.form-card icon="bi bi-receipt" title="Edit: {{ $invoice->invoice_no }}"
        :action="route('admin.invoices.update', $invoice)" :show-footer="false">
        @method('PUT')

        {{-- The invoice's own timestamp. A form that was opened before someone
             else changed the invoice is refused with a clear message instead
             of failing every line id it posts. --}}
        <input type="hidden" name="updated_at" value="{{ old('updated_at', $invoice->updated_at?->toDateTimeString()) }}">

        @if ($locked)
            <div class="row">
                <div class="col-md-6">
                    <div class="mb-3">
                        <label for="locked-customer">Customer</label>
                        <input type="text" id="locked-customer" class="form-control-plaintext" value="{{ $invoice->customer?->full_name }} ({{ $invoice->customer?->user?->email }})" readonly>
                    </div>
                </div>
                <div class="col-md-6">
                    <x-adminlte-select name="status" label="Status">
                        @foreach ($editableStatuses as $val => $lbl)
                            <option value="{{ $val }}" @selected(old('status', $invoice->status) === $val)>{{ $lbl }}</option>
                        @endforeach
                    </x-adminlte-select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <x-adminlte-input name="due_date" type="date" label="Due date" value="{{ old('due_date', $invoice->due_date?->format('Y-m-d')) }}" />
                </div>
                @unless ($invoice->isGstLocked())
                    <div class="col-md-6">
                        <x-adminlte-input name="invoice_date" type="date" label="Invoice date" value="{{ old('invoice_date', $invoice->invoice_date?->format('Y-m-d')) }}" />
                    </div>
                @endunless
            </div>
            @unless ($invoice->isGstLocked())
                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-input name="billing_name" label="Billing name" value="{{ old('billing_name', $invoice->billing_name) }}" />
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-input name="billing_email" type="email" label="Billing email" value="{{ old('billing_email', $invoice->billing_email) }}" />
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <x-adminlte-textarea name="billing_address" label="Billing address" rows="2">{{ old('billing_address', $invoice->billing_address) }}</x-adminlte-textarea>
                    </div>
                    <div class="col-md-6">
                        <x-adminlte-textarea name="shipping_address" label="Shipping address" rows="2">{{ old('shipping_address', $invoice->shipping_address) }}</x-adminlte-textarea>
                    </div>
                </div>
            @endunless
            <div class="row">
                @unless ($invoice->isGstLocked())
                    <div class="col-md-4">
                        <x-adminlte-input name="customer_gstin" label="Customer GSTIN" value="{{ old('customer_gstin', $invoice->customer_gstin) }}" />
                    </div>
                @endunless
                <div class="col-md-4">
                    <x-adminlte-input name="payment_terms" label="Payment terms" value="{{ old('payment_terms', $invoice->payment_terms) }}" placeholder="e.g. Net 30" />
                </div>
                <div class="col-md-4">
                    <x-adminlte-input name="reference" label="Reference" value="{{ old('reference', $invoice->reference) }}" />
                </div>
            </div>
            <x-adminlte-textarea name="remarks" label="Remarks" rows="2">{{ old('remarks', $invoice->remarks) }}</x-adminlte-textarea>
            <x-adminlte-textarea name="notes" label="Notes" rows="3">{{ old('notes', $invoice->notes) }}</x-adminlte-textarea>
            <x-adminlte-textarea name="edit_reason" label="Reason for change" rows="2">{{ old('edit_reason') }}</x-adminlte-textarea>

            <h5 class="mt-3">Line Items</h5>
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Description</th><th class="text-center">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Total</th></tr></thead>
                <tbody>
                    @forelse ($invoice->items as $item)
                        <tr>
                            <td>{{ $item->description }}</td>
                            <td class="text-center">{{ $item->quantity }}</td>
                            <td class="text-end">{{ number_format($item->unit_price, 2) }}</td>
                            <td class="text-end">{{ number_format($item->total, 2) }}</td>
                        </tr>
                    @empty
                        <x-ui.empty-table-row colSpan="4" icon="bi bi-list-ul" title="No items." />
                    @endforelse
                </tbody>
            </table>
        @else
            <div class="row">
                <div class="col-md-6">
                    {{-- The customer cannot be reassigned here: an invoice
                         belongs to the customer it was raised for. --}}
                    <div class="mb-3">
                        <label for="invoice-customer">Customer</label>
                        <input type="text" id="invoice-customer" class="form-control-plaintext" value="{{ $invoice->customer?->full_name }} ({{ $invoice->customer?->user?->email }})" readonly>
                    </div>
                </div>
                <div class="col-md-2">
                    <x-adminlte-input name="discount" type="number" step="0.01" min="0" label="Discount" value="{{ old('discount', number_format((float) $invoice->discount, 2, '.', '')) }}" />
                </div>
                <div class="col-md-2">
                    <x-adminlte-input name="round_off" type="number" step="0.01" label="Round off" value="{{ old('round_off', number_format((float) $invoice->round_off, 2, '.', '')) }}" />
                </div>
                <div class="col-md-2">
                    <x-adminlte-select name="status" label="Status">
                        @foreach ($editableStatuses as $val => $lbl)
                            <option value="{{ $val }}" @selected(old('status', $invoice->status) === $val)>{{ $lbl }}</option>
                        @endforeach
                    </x-adminlte-select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <x-adminlte-input name="due_date" type="date" label="Due date" value="{{ old('due_date', $invoice->due_date?->format('Y-m-d')) }}" />
                </div>
                <div class="col-md-6">
                    <x-adminlte-textarea name="notes" label="Notes" rows="3">{{ old('notes', $invoice->notes) }}</x-adminlte-textarea>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <x-adminlte-input name="invoice_date" type="date" label="Invoice date" value="{{ old('invoice_date', $invoice->invoice_date?->format('Y-m-d')) }}" />
                </div>
                <div class="col-md-6">
                    <x-adminlte-input name="customer_gstin" label="Customer GSTIN" value="{{ old('customer_gstin', $invoice->customer_gstin) }}" />
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <x-adminlte-input name="billing_name" label="Billing name" value="{{ old('billing_name', $invoice->billing_name) }}" />
                </div>
                <div class="col-md-6">
                    <x-adminlte-input name="billing_email" type="email" label="Billing email" value="{{ old('billing_email', $invoice->billing_email) }}" />
                </div>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <x-adminlte-textarea name="billing_address" label="Billing address" rows="2">{{ old('billing_address', $invoice->billing_address) }}</x-adminlte-textarea>
                </div>
                <div class="col-md-6">
                    <x-adminlte-textarea name="shipping_address" label="Shipping address" rows="2">{{ old('shipping_address', $invoice->shipping_address) }}</x-adminlte-textarea>
                </div>
            </div>
            <div class="row">
                <div class="col-md-4">
                    <x-adminlte-input name="payment_terms" label="Payment terms" value="{{ old('payment_terms', $invoice->payment_terms) }}" placeholder="e.g. Net 30" />
                </div>
                <div class="col-md-4">
                    <x-adminlte-input name="reference" label="Reference" value="{{ old('reference', $invoice->reference) }}" />
                </div>
                <div class="col-md-4">
                    <x-adminlte-select name="place_of_supply_code" label="Place of supply">
                        <option value="">Select state...</option>
                        @foreach (\App\Support\GstStateCodes::options() as $code => $label)
                            <option value="{{ $code }}" @selected((string) old('place_of_supply_code', $invoice->place_of_supply_code) === (string) $code)>{{ $label }}</option>
                        @endforeach
                    </x-adminlte-select>
                </div>
            </div>
            <x-adminlte-textarea name="remarks" label="Remarks" rows="2">{{ old('remarks', $invoice->remarks) }}</x-adminlte-textarea>
            <x-adminlte-textarea name="edit_reason" label="Reason for change" rows="2">{{ old('edit_reason') }}</x-adminlte-textarea>

            <h5 class="mt-3">Line Items</h5>
            <p class="form-text mb-2">Leave blank to use the product/global GST rate.</p>
            @php
                // The rows the form shows: the submitted ones when a
                // validation failed (so a line the admin added is not
                // silently dropped), the stored ones otherwise.
                $rows = $submittedItems ?? $invoice->items->map(fn ($item) => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'hsn_sac_code' => $item->hsn_sac_code,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'tax_rate_override' => $item->tax_rate_override,
                ])->all();
            @endphp
            <div id="line-items">
                @foreach ($rows as $i => $row)
                    <div class="row g-2 mb-2 line-item">
                        {{-- The line's identity. Without it the save cannot tell
                             which stored row a submitted line came from, and
                             the recreated line loses its product link (which
                             also drives per-product GST) and the configurable
                             options it bills for. --}}
                        <input type="hidden" name="items[{{ $i }}][id]" value="{{ old("items.$i.id", $row['id'] ?? null) }}">
                        <div class="col-md-3"><input type="text" name="items[{{ $i }}][description]" class="form-control form-control-sm" value="{{ old("items.$i.description", $row['description'] ?? '') }}" placeholder="Description" aria-label="Line item description" required></div>
                        <div class="col-md-1"><input type="text" name="items[{{ $i }}][hsn_sac_code]" class="form-control form-control-sm" value="{{ old("items.$i.hsn_sac_code", $row['hsn_sac_code'] ?? '') }}" placeholder="HSN/SAC" aria-label="Line item HSN/SAC"></div>
                        <div class="col-md-1"><input type="number" name="items[{{ $i }}][quantity]" class="form-control form-control-sm" value="{{ old("items.$i.quantity", $row['quantity'] ?? 1) }}" min="1" aria-label="Line item quantity" required></div>
                        <div class="col-md-2"><input type="number" name="items[{{ $i }}][unit_price]" class="form-control form-control-sm" step="0.01" min="0" value="{{ old("items.$i.unit_price", $row['unit_price'] ?? 0) }}" placeholder="Unit price" aria-label="Line item unit price" required></div>
                        <div class="col-md-2"><input type="number" name="items[{{ $i }}][tax_rate_override]" class="form-control form-control-sm" step="0.01" min="0" max="100" placeholder="GST % (auto)" aria-label="Line item GST rate override" value="{{ old("items.$i.tax_rate_override", $row['tax_rate_override'] ?? '') }}"></div>
                        <div class="col-md-2"><span class="line-total d-block pt-1 text-end fw-semibold" aria-label="Line total">{{ number_format((float) old("items.$i.quantity", $row['quantity'] ?? 0) * (float) old("items.$i.unit_price", $row['unit_price'] ?? 0), 2) }}</span></div>
                        <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger remove-item" aria-label="Remove line item"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
                    </div>
                @endforeach
            </div>
            <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="add-item"><i class="bi bi-plus-lg me-1"></i> Add Line</button>

            <div class="row mt-3">
                <div class="col-md-6 offset-md-3">
                    <div class="d-flex justify-content-between"><span>Subtotal</span><span id="edit-subtotal">0.00</span></div>
                    <div class="d-flex justify-content-between text-muted"><span>Less discount</span><span id="edit-discount">0.00</span></div>
                    <div class="d-flex justify-content-between fw-semibold border-top pt-1 mt-1"><span>Total before tax</span><span id="edit-due">0.00</span></div>
                    <div class="form-text">Tax is computed from the saved lines — GST settings decide the rate.</div>
                </div>
            </div>
        @endif

        <div class="mh-form-card__footer d-flex gap-2 mt-3">
            <a href="{{ route('admin.invoices.show', $invoice) }}" class="btn btn-outline-secondary">Cancel</a>
            @unless ($locked)
                <button type="submit" name="_preview" value="1" class="btn btn-outline-secondary">Preview impact</button>
            @endunless
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-check-lg me-1" aria-hidden="true"></i>
                Save Changes
            </button>
        </div>
    </x-adminlte.partials.form-card>

    @if (!$locked)
        @push('js')
        <script>
            let idx = {{ count($rows ?? []) }};

            // The line total and the header totals, live. Tax is the server's
            // job (GST settings decide the rate), so the strip stops at the
            // total before tax and says so.
            function lineTotal(row) {
                const qty = parseFloat(row.querySelector('input[name*="quantity"]')?.value) || 0;
                const price = parseFloat(row.querySelector('input[name*="unit_price"]')?.value) || 0;

                return qty * price;
            }

            function recalcTotals() {
                let subtotal = 0;
                const rows = document.querySelectorAll('#line-items .line-item');

                rows.forEach(function (row) {
                    const total = lineTotal(row);
                    subtotal += total;
                    const cell = row.querySelector('.line-total');
                    if (cell) { cell.textContent = total.toFixed(2); }
                });

                const discount = parseFloat(document.querySelector('input[name="discount"]')?.value) || 0;

                const subtotalEl = document.getElementById('edit-subtotal');
                if (subtotalEl) { subtotalEl.textContent = subtotal.toFixed(2); }

                const discountEl = document.getElementById('edit-discount');
                if (discountEl) { discountEl.textContent = discount.toFixed(2); }

                const dueEl = document.getElementById('edit-due');
                if (dueEl) { dueEl.textContent = Math.max(0, subtotal - discount).toFixed(2); }

                // An invoice needs at least one line: the last row's remove
                // button is disabled rather than leaving an empty form that
                // the server would refuse.
                rows.forEach(function (row) {
                    const button = row.querySelector('.remove-item');
                    if (button) { button.disabled = rows.length <= 1; }
                });
            }

            document.getElementById('add-item').addEventListener('click', function() {
                const html = `<div class="row g-2 mb-2 line-item">
                    <div class="col-md-3"><input type="text" name="items[${idx}][description]" class="form-control form-control-sm" placeholder="Description" aria-label="Line item description" required></div>
                    <div class="col-md-1"><input type="text" name="items[${idx}][hsn_sac_code]" class="form-control form-control-sm" placeholder="HSN/SAC" aria-label="Line item HSN/SAC"></div>
                    <div class="col-md-1"><input type="number" name="items[${idx}][quantity]" class="form-control form-control-sm" value="1" min="1" aria-label="Line item quantity" required></div>
                    <div class="col-md-2"><input type="number" name="items[${idx}][unit_price]" class="form-control form-control-sm" step="0.01" min="0" placeholder="Unit price" aria-label="Line item unit price" required></div>
                    <div class="col-md-2"><input type="number" name="items[${idx}][tax_rate_override]" class="form-control form-control-sm" step="0.01" min="0" max="100" placeholder="GST % (auto)" aria-label="Line item GST rate override"></div>
                    <div class="col-md-2"><span class="line-total d-block pt-1 text-end fw-semibold" aria-label="Line total">0.00</span></div>
                    <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger remove-item" aria-label="Remove line item"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
                </div>`;
                document.getElementById('line-items').insertAdjacentHTML('beforeend', html);
                idx++;
                recalcTotals();
            });

            document.getElementById('line-items').addEventListener('click', function(e) {
                if (e.target.closest('.remove-item')) {
                    e.target.closest('.line-item').remove();
                    recalcTotals();
                }
            });

            document.getElementById('line-items').addEventListener('input', recalcTotals);

            const discountField = document.querySelector('input[name="discount"]');
            if (discountField) { discountField.addEventListener('input', recalcTotals); }

            recalcTotals();
        </script>
        @endpush
    @endif
@stop
