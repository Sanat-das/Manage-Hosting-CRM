@extends('adminlte::page')

@php
    $activeTab = (string) request()->query('tab', 'items');
    $canCreateAdjustment = (bool) auth()->user()?->can('invoices.edit');
    $showAdjustmentsTab = $adjustments->isNotEmpty() || $canCreateAdjustment;
    $tabs = [
        ['id' => 'items', 'label' => 'Line Items', 'icon' => 'bi bi-list-ul', 'badge' => $invoice->items->count()],
        ['id' => 'gst', 'label' => 'GST', 'icon' => 'bi bi-percent', 'badge' => ($gstBreakdown['tax'] ?? 0) > 0 ? '₹'.number_format((float) $gstBreakdown['tax'], 0) : null],
        ['id' => 'payments', 'label' => 'Payments', 'icon' => 'bi bi-cash-coin', 'badge' => $invoice->payments->count()],
    ];
    // Credit / debit notes: shown once the invoice has any, or to whoever can raise one.
    if ($showAdjustmentsTab) {
        $tabs[] = ['id' => 'adjustments', 'label' => 'Adjustments', 'icon' => 'bi bi-journal-text', 'badge' => $adjustments->count() ?: null];
    }
    $tabs[] = ['id' => 'summary', 'label' => 'Summary', 'icon' => 'bi bi-info-circle'];
    $dueAmount = max(0, (float) $invoice->total - (float) ($invoice->paid_amount ?? 0));
    $isOverdue = $dueAmount > 0 && $invoice->due_date && $invoice->due_date->isPast() && ! in_array($invoice->status, [\App\Models\Invoice::STATUS_PAID, \App\Models\Invoice::STATUS_VOID, \App\Models\Invoice::STATUS_CANCELLED], true);
    $isPaid = in_array($invoice->status, [\App\Models\Invoice::STATUS_PAID], true);
@endphp

@section('title', $invoice->invoice_no)

@section('content_header')
    <x-ui.page-header title="{{ $invoice->invoice_no }}" subtitle="View invoice details, payments and GST breakdown" :breadcrumbs="[['label' => __('adminlte.home'), 'url' => url('/')], ['label' => 'Invoices', 'url' => route('admin.invoices.index')], ['label' => $invoice->invoice_no, 'active' => true]]" />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />
    @if ($errors->has('send'))
        <x-adminlte-alert theme="danger" dismissible>{{ $errors->first('send') }}</x-adminlte-alert>
    @endif
    @if ($errors->has('payment'))
        <x-adminlte-alert theme="danger" dismissible>{{ $errors->first('payment') }}</x-adminlte-alert>
    @endif

    {{-- Header card --}}
    <x-adminlte-card>
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="d-flex align-items-center justify-content-center rounded-circle bg-primary text-white"
                 style="width: 56px; height: 56px; font-size: 1.25rem; flex-shrink: 0;">
                <i class="bi bi-receipt"></i>
            </div>
            <div class="flex-grow-1" style="min-width: 240px;">
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <h4 class="mb-0">{{ $invoice->invoice_no }}</h4>
                    <x-adminlte.partials.status-badge :status="$invoice->status" />
                    <span class="badge text-bg-info">₹{{ number_format((float) $invoice->total, 2) }}</span>
                    @if ($isOverdue)
                        <span class="badge text-bg-danger">Overdue</span>
                    @elseif ($dueAmount > 0 && $dueAmount < (float) $invoice->total)
                        <span class="badge text-bg-warning">Partial</span>
                    @elseif ($isPaid)
                        <span class="badge text-bg-success">Paid</span>
                    @endif
                    @if ($invoice->due_date)
                        <span class="badge {{ $isOverdue ? 'text-bg-danger' : 'text-bg-secondary' }}">Due {{ $invoice->due_date->format('M j, Y') }}</span>
                    @endif
                </div>
                <div class="text-muted mt-1 d-flex flex-wrap align-items-center gap-2">
                    @if ($invoice->customer)
                        <span>
                            <i class="bi bi-person me-1"></i>
                            <a href="{{ route('admin.customers.show', $invoice->customer) }}" class="text-decoration-none">{{ $invoice->billing_name ?: $invoice->customer->full_name }}</a>
                            @if ($invoice->billing_email ?: $invoice->customer->user?->email)
                                <span class="text-muted">({{ $invoice->billing_email ?: $invoice->customer->user?->email }})</span>
                            @endif
                        </span>
                        <span class="d-none d-sm-inline mx-1">|</span>
                    @endif
                    <span><i class="bi bi-calendar3 me-1"></i>Created {{ $invoice->created_at?->format('M j, Y') ?? '—' }}</span>
                    <span class="d-none d-sm-inline mx-1">|</span>
                    <span class="{{ $isOverdue ? 'text-danger fw-semibold' : '' }}"><i class="bi bi-calendar-x me-1"></i>Due {{ $invoice->due_date?->format('M j, Y') ?? '—' }}</span>
                    @if ($invoice->order_id)
                        <span class="d-none d-sm-inline mx-1">|</span>
                        <span><i class="bi bi-cart3 me-1"></i>Order #{{ $invoice->order_id }}</span>
                    @endif
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <a href="{{ route('admin.invoices.pdf', $invoice) }}" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-file-pdf me-1"></i> PDF
                </a>
                @can('invoices.view')
                    <a href="{{ route('admin.invoices.history', $invoice) }}" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-clock-history me-1"></i> History
                    </a>
                @endcan
                @can('invoices.edit')
                    <a href="{{ route('admin.invoices.edit', $invoice) }}" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-pencil me-1"></i> Edit
                    </a>
                @endcan
                @can('invoices.edit')
                    @if ($invoice->isFinanciallyEditable())
                        <button type="button" class="btn btn-sm btn-outline-warning" data-bs-toggle="collapse" data-bs-target="#transferCustomerForm" aria-expanded="false" aria-controls="transferCustomerForm">
                            <i class="bi bi-arrow-left-right me-1"></i> Transfer Customer
                        </button>
                    @endif
                @endcan
                @can('invoices.edit')
                    @if ($periodLocked)
                        <button type="button" class="btn btn-sm btn-outline-warning" data-bs-toggle="collapse" data-bs-target="#periodCorrectionForm" aria-expanded="false" aria-controls="periodCorrectionForm">
                            <i class="bi bi-lock me-1"></i> Request period correction
                        </button>
                    @endif
                @endcan
                @can('invoices.edit')
                    @if (! in_array($invoice->status, [\App\Models\Invoice::STATUS_VOID, \App\Models\Invoice::STATUS_CANCELLED], true))
                        <form method="POST" action="{{ route('admin.invoices.send', $invoice) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-envelope me-1"></i> Send Invoice
                            </button>
                        </form>
                    @endif
                @endcan
                @can('payments.create')
                    @if (! in_array($invoice->status, [\App\Models\Invoice::STATUS_PAID, \App\Models\Invoice::STATUS_VOID, \App\Models\Invoice::STATUS_CANCELLED], true))
                        <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="collapse" data-bs-target="#recordPaymentForm" aria-expanded="false" aria-controls="recordPaymentForm">
                            <i class="bi bi-cash-coin me-1"></i> Record Payment
                        </button>
                    @endif
                @endcan
            </div>
        </div>
    </x-adminlte-card>

    {{-- Metric row --}}
    <x-adminlte.partials.metric-cards :items="[
        ['title' => '₹'.number_format((float) $invoice->total, 2), 'text' => 'Total', 'icon' => 'bi bi-receipt', 'theme' => 'primary'],
        ['title' => '₹'.number_format((float) ($invoice->paid_amount ?? 0), 2), 'text' => 'Paid', 'icon' => 'bi bi-check-circle', 'theme' => $isPaid ? 'success' : 'secondary'],
        ['title' => '₹'.number_format($dueAmount, 2), 'text' => 'Due', 'icon' => 'bi bi-exclamation-circle', 'theme' => $dueAmount > 0 ? 'danger' : 'success'],
        ['title' => ucfirst(str_replace('_', ' ', (string) $invoice->status)), 'text' => 'Status', 'icon' => 'bi bi-wallet2', 'theme' => $isPaid ? 'success' : ($isOverdue ? 'danger' : 'warning')],
    ]" />

    {{-- Record Payment collapse --}}
    @can('payments.create')
        @if (! in_array($invoice->status, [\App\Models\Invoice::STATUS_PAID, \App\Models\Invoice::STATUS_VOID, \App\Models\Invoice::STATUS_CANCELLED], true))
            <div class="collapse mb-3 {{ $errors->any() ? 'show' : '' }}" id="recordPaymentForm">
                <x-adminlte.partials.form-card icon="bi bi-cash-coin" title="Record Payment — {{ $invoice->invoice_no }}"
                    :action="route('admin.invoices.payment', $invoice)" submit-label="Record Payment" submit-icon="bi bi-check-lg">
                    <div class="row">
                        <div class="col-md-4">
                            <x-adminlte-input name="amount" type="number" step="0.01" min="0.01" label="Amount" value="{{ old('amount', number_format($invoice->dueAmount(), 2, '.', '')) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-adminlte-select name="method" label="Method" required>
                                @foreach (\App\Models\Payment::METHOD_LABELS as $k => $v)
                                    <option value="{{ $k }}" @selected(old('method') === $k)>{{ $v }}</option>
                                @endforeach
                            </x-adminlte-select>
                        </div>
                        <div class="col-md-4">
                            <x-adminlte-input name="transaction_id" label="Transaction ID" value="{{ old('transaction_id') }}" placeholder="Optional" />
                        </div>
                    </div>
                    <x-adminlte-textarea name="notes" label="Notes" rows="2">{{ old('notes') }}</x-adminlte-textarea>
                </x-adminlte.partials.form-card>
            </div>
        @endif
    @endcan

    {{-- Transfer customer collapse --}}
    @can('invoices.edit')
        @if ($invoice->isFinanciallyEditable())
            <div class="collapse mb-3 {{ $errors->hasAny(['customer_id', 'reason', 'move_credit', 'invoice']) ? 'show' : '' }}" id="transferCustomerForm">
                <x-adminlte.partials.form-card icon="bi bi-arrow-left-right" title="Transfer customer — {{ $invoice->invoice_no }}"
                    :action="route('admin.invoices.transfer', $invoice)" submit-label="Transfer invoice to customer" submit-icon="bi bi-arrow-left-right">
                    <div class="alert alert-warning d-flex gap-2 align-items-start" role="alert">
                        <i class="bi bi-exclamation-triangle-fill mt-1" aria-hidden="true"></i>
                        <div class="small">
                            Payments and their allocations move with the invoice. The transfer is recorded in the invoice's version history.
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <x-adminlte-select name="customer_id" label="New customer" required>
                                <option value="">Select a customer…</option>
                                @foreach ($customers as $candidate)
                                    @if ((int) $candidate->id !== (int) $invoice->customer_id)
                                        <option value="{{ $candidate->id }}" @selected((string) old('customer_id') === (string) $candidate->id)>
                                            {{ $candidate->full_name }}@if ($candidate->user?->email) ({{ $candidate->user->email }})@endif
                                        </option>
                                    @endif
                                @endforeach
                            </x-adminlte-select>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check mt-md-4 pt-md-2">
                                <input type="hidden" name="move_credit" value="0">
                                <input class="form-check-input" type="checkbox" name="move_credit" value="1" id="move_credit" @checked(old('move_credit', true))>
                                <label class="form-check-label" for="move_credit">Move any unused overpayment credit from this invoice</label>
                            </div>
                        </div>
                    </div>
                    <x-adminlte-textarea name="reason" label="Reason" rows="2" required placeholder="Why is this invoice being reassigned?"></x-adminlte-textarea>
                </x-adminlte.partials.form-card>
            </div>
        @endif
    @endcan

    {{-- Period correction request collapse: only when the invoice's period is locked or closed --}}
    @can('invoices.edit')
        @if ($periodLocked)
            <div class="collapse mb-3 {{ $errors->hasAny(['reason', 'period', 'invoice']) ? 'show' : '' }}" id="periodCorrectionForm">
                <x-adminlte.partials.form-card icon="bi bi-lock" title="Request period correction — {{ $invoice->invoice_no }}"
                    :action="route('admin.invoices.correction-requests.store', $invoice)" submit-label="Submit request" submit-icon="bi bi-send">
                    <div class="alert alert-warning d-flex gap-2 align-items-start" role="alert">
                        <i class="bi bi-exclamation-triangle-fill mt-1" aria-hidden="true"></i>
                        <div class="small">
                            <strong>{{ $period->name }} is {{ $period->status }}.</strong>
                            Direct edits are blocked while the period is locked or closed. A request is reviewed by an
                            authorized user, who must approve it before the period is reopened for the correction.
                        </div>
                    </div>
                    <x-adminlte-textarea name="reason" label="Reason" rows="2" required maxlength="1000"
                        placeholder="What needs correcting and why?"></x-adminlte-textarea>
                </x-adminlte.partials.form-card>
            </div>
        @endif
    @endcan

    {{-- Tabbed detail --}}
    <x-adminlte-card>
        <x-adminlte.partials.detail-tabs :tabs="$tabs" :active-tab="$activeTab">
            {{-- Line Items --}}
            <div class="tab-pane fade {{ $activeTab === 'items' ? 'show active' : '' }}" id="items" role="tabpanel" aria-labelledby="items-tab">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h6 class="text-muted mb-0"><i class="bi bi-list-ul me-1"></i> Line Items <span class="badge text-bg-secondary ms-1">{{ $invoice->items->count() }}</span></h6>
                    <span class="text-muted small">Due ₹{{ number_format($dueAmount, 2) }} · Total ₹{{ number_format((float) $invoice->total, 2) }}</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Description</th><th class="text-center">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($invoice->items as $item)
                                <tr>
                                    <td>
                                        {{ $item->description }}
                                        @if ($item->hsn_sac_code)
                                            <div class="text-muted small">HSN/SAC: {{ $item->hsn_sac_code }}</div>
                                        @endif
                                        {{-- What the line bills for: the RAM / storage / support
                                             snapshotted onto it when the invoice was raised. --}}
                                        @include('partials._selected_options', [
                                            'entries' => $item->config_options['options'] ?? [],
                                            'modifiersByLink' => [],
                                            'cycle' => $item->config_options['billing_cycle'] ?? 'monthly',
                                            'includeUnselected' => false,
                                        ])
                                    </td>
                                    <td class="text-center">{{ $item->quantity }}</td>
                                    <td class="text-end">{{ number_format((float) $item->unit_price, 2) }}</td>
                                    <td class="text-end fw-bold">{{ number_format((float) $item->total, 2) }}</td>
                                </tr>
                            @empty
                                <x-ui.empty-table-row colSpan="4" icon="bi bi-list-ul" title="No items." />
                            @endforelse
                        </tbody>
                        @if ($invoice->items->isNotEmpty())
                            <tfoot>
                                <tr>
                                    <th colspan="3" class="text-end">Total</th>
                                    <th class="text-end">₹{{ number_format((float) $invoice->total, 2) }}</th>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>

            {{-- GST Breakdown --}}
            <div class="tab-pane fade {{ $activeTab === 'gst' ? 'show active' : '' }}" id="gst" role="tabpanel" aria-labelledby="gst-tab">
                @if (($gstBreakdown['tax'] ?? 0) > 0)
                    <div class="row text-center g-3">
                        @if (($gstBreakdown['type'] ?? '') === 'intra')
                            <div class="col-4">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted small">CGST</div>
                                    <div class="fs-5 fw-bold">₹{{ number_format((float) $gstBreakdown['cgst'], 2) }}</div>
                                    <div class="text-muted small">@ {{ $gstBreakdown['cgst_rate'] }}%</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted small">SGST</div>
                                    <div class="fs-5 fw-bold">₹{{ number_format((float) $gstBreakdown['sgst'], 2) }}</div>
                                    <div class="text-muted small">@ {{ $gstBreakdown['sgst_rate'] }}%</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted small">Total GST</div>
                                    <div class="fs-5 fw-bold">₹{{ number_format((float) $gstBreakdown['tax'], 2) }}</div>
                                    <div class="text-muted small">CGST + SGST</div>
                                </div>
                            </div>
                        @else
                            <div class="col-6">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted small">IGST</div>
                                    <div class="fs-5 fw-bold">₹{{ number_format((float) $gstBreakdown['igst'], 2) }}</div>
                                    <div class="text-muted small">@ {{ $gstBreakdown['igst_rate'] }}%</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted small">Total GST</div>
                                    <div class="fs-5 fw-bold">₹{{ number_format((float) $gstBreakdown['tax'], 2) }}</div>
                                    <div class="text-muted small">IGST</div>
                                </div>
                            </div>
                        @endif
                    </div>
                    <div class="mt-3 border rounded p-3 bg-body-tertiary">
                        <div class="row g-2 small text-center">
                            <div class="col-md-3"><span class="text-muted">Subtotal</span><div class="fw-semibold">₹{{ number_format((float) $invoice->amount, 2) }}</div></div>
                            <div class="col-md-3"><span class="text-muted">Tax</span><div class="fw-semibold">₹{{ number_format((float) $invoice->tax, 2) }}</div></div>
                            <div class="col-md-3"><span class="text-muted">Discount</span><div class="fw-semibold">-₹{{ number_format((float) $invoice->discount, 2) }}</div></div>
                            <div class="col-md-3"><span class="text-muted">Total</span><div class="fw-bold">₹{{ number_format((float) $invoice->total, 2) }}</div></div>
                        </div>
                    </div>
                @else
                    <div class="text-center py-4 border rounded bg-body-tertiary">
                        <i class="bi bi-percent text-muted" style="font-size: 1.5rem;"></i>
                        <p class="text-muted mb-1 mt-2">No GST applied.</p>
                        <p class="text-muted small mb-0">GST breakdown will appear here when tax is calculated.</p>
                    </div>
                @endif
                @if ($invoice->place_of_supply_code)
                    <div class="mt-3 small">
                        <span class="text-muted">Place of Supply</span>
                        <div class="fw-semibold">{{ $invoice->place_of_supply_code }}</div>
                    </div>
                @endif

                {{-- Statutory reporting: the IRN and GSTR-1 record, and the
                     actions that maintain them. These values are a record of
                     what was filed with the IRP and the return, which is why
                     the document fields feeding them freeze once set. --}}
                @php
                    $irnBadge = match ($invoice->irn_status) {
                        'generated' => 'success',
                        'cancelled' => 'danger',
                        default => 'secondary',
                    };
                    $gstr1Badge = match ($invoice->gstr1_status) {
                        'reported' => 'info',
                        'filed' => 'success',
                        default => 'secondary',
                    };
                @endphp
                <div class="mt-4 border-top pt-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                        <h6 class="text-muted mb-0"><i class="bi bi-shield-check me-1"></i> Statutory reporting</h6>
                        <div class="d-flex flex-wrap gap-2">
                            <span class="badge text-bg-{{ $irnBadge }}">IRN {{ ucfirst(str_replace('_', ' ', (string) $invoice->irn_status)) }}</span>
                            <span class="badge text-bg-{{ $gstr1Badge }}">GSTR-1 {{ ucfirst(str_replace('_', ' ', (string) $invoice->gstr1_status)) }}</span>
                        </div>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-md-6">
                            <span class="text-muted">IRN</span>
                            <div class="font-monospace text-break">{{ $invoice->irn ?: '—' }}</div>
                        </div>
                        <div class="col-md-2"><span class="text-muted">Ack no</span><div>{{ $invoice->ack_no ?: '—' }}</div></div>
                        <div class="col-md-2"><span class="text-muted">Ack date</span><div>{{ $invoice->ack_date?->format('M j, Y H:i') ?? '—' }}</div></div>
                        <div class="col-md-2"><span class="text-muted">IRN generated</span><div>{{ $invoice->irn_generated_at?->format('M j, Y H:i') ?? '—' }}</div></div>
                        <div class="col-md-3"><span class="text-muted">IRN cancelled</span><div>{{ $invoice->irn_cancelled_at?->format('M j, Y H:i') ?? '—' }}</div></div>
                        <div class="col-md-5"><span class="text-muted">Cancellation reason</span><div>{{ $invoice->irn_cancel_reason ?: '—' }}</div></div>
                        <div class="col-md-2"><span class="text-muted">GSTR-1 period</span><div>{{ $invoice->gstr1_period ?: '—' }}</div></div>
                        <div class="col-md-2"><span class="text-muted">GSTR-1 reported</span><div>{{ $invoice->gstr1_reported_at?->format('M j, Y H:i') ?? '—' }}</div></div>
                    </div>

                    @can('invoices.edit')
                        @php
                            $statutoryTerminal = in_array($invoice->status, [\App\Models\Invoice::STATUS_DRAFT, \App\Models\Invoice::STATUS_VOID, \App\Models\Invoice::STATUS_CANCELLED, \App\Models\Invoice::STATUS_REFUNDED], true);
                        @endphp

                        @if (! $invoice->hasGeneratedIrn() && ! $statutoryTerminal)
                            <form method="POST" action="{{ route('admin.invoices.e-invoice', $invoice) }}" class="border rounded p-3 mt-3">
                                @csrf
                                <div class="fw-semibold small mb-2"><i class="bi bi-upc-scan me-1"></i> Record IRN</div>
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-4">
                                        <label class="form-label small mb-1" for="e_invoice_irn">IRN</label>
                                        <input type="text" class="form-control form-control-sm" id="e_invoice_irn" name="irn" maxlength="64" value="{{ old('irn') }}" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1" for="e_invoice_ack_no">Ack no</label>
                                        <input type="text" class="form-control form-control-sm" id="e_invoice_ack_no" name="ack_no" maxlength="20" value="{{ old('ack_no') }}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small mb-1" for="e_invoice_ack_date">Ack date</label>
                                        <input type="datetime-local" class="form-control form-control-sm" id="e_invoice_ack_date" name="ack_date" value="{{ old('ack_date') }}">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small mb-1" for="e_invoice_qr_code">QR code</label>
                                        <input type="text" class="form-control form-control-sm" id="e_invoice_qr_code" name="qr_code" maxlength="2000" value="{{ old('qr_code') }}">
                                    </div>
                                    <div class="col-md-1">
                                        <button type="submit" class="btn btn-sm btn-primary w-100">Save</button>
                                    </div>
                                </div>
                            </form>
                        @endif

                        @if ($invoice->hasGeneratedIrn())
                            <form method="POST" action="{{ route('admin.invoices.e-invoice.cancel', $invoice) }}" class="border rounded p-3 mt-3">
                                @csrf
                                <div class="fw-semibold small mb-2"><i class="bi bi-x-octagon me-1"></i> Cancel IRN</div>
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-9">
                                        <label class="form-label small mb-1" for="e_invoice_cancel_reason">Reason</label>
                                        <input type="text" class="form-control form-control-sm" id="e_invoice_cancel_reason" name="reason" maxlength="255" value="{{ old('reason') }}" required>
                                    </div>
                                    <div class="col-md-3">
                                        <button type="submit" class="btn btn-sm btn-outline-danger w-100">Cancel IRN</button>
                                    </div>
                                </div>
                                <div class="form-text">Cancellation is only possible within 24 hours of generation. After that, raise a credit note or void and reissue the invoice.</div>
                            </form>
                        @endif

                        @if (! $statutoryTerminal)
                            <form method="POST" action="{{ route('admin.invoices.gstr1', $invoice) }}" class="border rounded p-3 mt-3">
                                @csrf
                                <div class="fw-semibold small mb-2"><i class="bi bi-journal-check me-1"></i> GSTR-1</div>
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-4">
                                        <label class="form-label small mb-1" for="gstr1_period">Period</label>
                                        <input type="month" class="form-control form-control-sm" id="gstr1_period" name="period" value="{{ old('period', $invoice->gstr1_period) }}" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small mb-1" for="gstr1_status">Status</label>
                                        <select class="form-select form-select-sm" id="gstr1_status" name="status" required>
                                            <option value="reported" @selected(old('status', $invoice->gstr1_status) === 'reported')>Reported</option>
                                            <option value="filed" @selected(old('status', $invoice->gstr1_status) === 'filed')>Filed</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <button type="submit" class="btn btn-sm btn-primary w-100">Record GSTR-1</button>
                                    </div>
                                </div>
                            </form>
                        @endif
                    @endcan
                </div>
            </div>

            {{-- Payments --}}
            <div class="tab-pane fade {{ $activeTab === 'payments' ? 'show active' : '' }}" id="payments" role="tabpanel" aria-labelledby="payments-tab">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="text-muted mb-0"><i class="bi bi-cash-coin me-1"></i> Payment History</h6>
                    <span class="badge text-bg-secondary">{{ $invoice->payments->count() }} {{ \Illuminate\Support\Str::plural('payment', $invoice->payments->count()) }}</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr><th>Date</th><th>Method</th><th>Transaction ID</th><th class="text-end">Amount</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($invoice->payments as $payment)
                                <tr>
                                    <td class="text-muted">{{ $payment->created_at?->format('M j, Y H:i') }}</td>
                                    <td>{{ \App\Models\Payment::METHOD_LABELS[$payment->method] ?? ucfirst(str_replace('_', ' ', $payment->method)) }}</td>
                                    <td class="text-muted">{{ $payment->transaction_id ?? '—' }}</td>
                                    <td class="text-end fw-bold">₹{{ number_format((float) $payment->amount, 2) }}</td>
                                </tr>
                            @empty
                                <x-ui.empty-table-row colSpan="4" icon="bi bi-cash-coin" title="No payments recorded." />
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Adjustments (credit / debit notes) --}}
            @if ($showAdjustmentsTab)
                <div class="tab-pane fade {{ $activeTab === 'adjustments' ? 'show active' : '' }}" id="adjustments" role="tabpanel" aria-labelledby="adjustments-tab">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="text-muted mb-0">
                            <i class="bi bi-journal-text me-1"></i> Credit &amp; Debit Notes
                            <span class="badge text-bg-secondary ms-1">{{ $adjustments->count() }}</span>
                        </h6>
                        @can('invoices.edit')
                            <a href="{{ route('admin.invoices.adjustments.create', $invoice) }}" class="btn btn-sm btn-primary">
                                <i class="bi bi-plus-lg me-1"></i> Create credit/debit note
                            </a>
                        @endcan
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Note #</th>
                                    <th>Date</th>
                                    <th class="text-end">Total</th>
                                    <th>Status</th>
                                    <th>Linked Invoice</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($adjustments as $adjustment)
                                    <tr>
                                        <td>
                                            <span class="badge rounded-pill {{ $adjustment->isCredit() ? 'text-bg-info' : 'text-bg-warning' }}">
                                                {{ $adjustment->isCredit() ? 'Credit' : 'Debit' }}
                                            </span>
                                        </td>
                                        <td class="font-monospace">{{ $adjustment->adjustment_no ?? 'Draft' }}</td>
                                        <td class="text-muted">{{ $adjustment->adjustment_date?->format('M j, Y') ?? '—' }}</td>
                                        <td class="text-end fw-bold">₹{{ number_format((float) $adjustment->total, 2) }}</td>
                                        <td>
                                            <x-adminlte.partials.status-badge :status="$adjustment->status" :map="['draft' => 'secondary', 'issued' => 'info', 'applied' => 'success', 'cancelled' => 'dark']" />
                                            @if ($adjustment->cancellation_reason)
                                                <div class="small text-muted mt-1">{{ $adjustment->cancellation_reason }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($adjustment->linkedInvoice)
                                                <a href="{{ route('admin.invoices.show', $adjustment->linkedInvoice) }}" class="text-decoration-none">{{ $adjustment->linkedInvoice->invoice_no }}</a>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            @can('invoices.edit')
                                                @if ($adjustment->status === \App\Models\BillingAdjustment::STATUS_DRAFT)
                                                    <form method="POST" action="{{ route('admin.invoices.adjustments.issue', [$invoice, $adjustment]) }}" class="d-inline">
                                                        @csrf
                                                        <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-hash me-1"></i> Issue</button>
                                                    </form>
                                                @elseif ($adjustment->status === \App\Models\BillingAdjustment::STATUS_ISSUED)
                                                    <form method="POST" action="{{ route('admin.invoices.adjustments.apply', [$invoice, $adjustment]) }}" class="d-inline">
                                                        @csrf
                                                        <button type="submit" class="btn btn-sm btn-outline-success"><i class="bi bi-check2-circle me-1"></i> Apply</button>
                                                    </form>
                                                @else
                                                    <span class="text-muted small">—</span>
                                                @endif
                                            @endcan
                                            @if (in_array($adjustment->status, [\App\Models\BillingAdjustment::STATUS_DRAFT, \App\Models\BillingAdjustment::STATUS_ISSUED], true))
                                                @can($adjustment->isCredit() ? 'creditNote' : 'debitNote', $invoice)
                                                    <form method="POST" action="{{ route('admin.invoices.adjustments.cancel', [$invoice, $adjustment]) }}" class="d-inline-flex align-items-center gap-1 mt-1">
                                                        @csrf
                                                        <input type="text" name="reason" class="form-control form-control-sm" style="max-width: 12rem;" placeholder="Cancellation reason" aria-label="Cancellation reason" required maxlength="1000">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i> Cancel</button>
                                                    </form>
                                                @endcan
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <x-ui.empty-table-row colSpan="7" icon="bi bi-journal-text" title="No credit or debit notes." />
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            {{-- Summary --}}
            <div class="tab-pane fade {{ $activeTab === 'summary' ? 'show active' : '' }}" id="summary" role="tabpanel" aria-labelledby="summary-tab">
                <div class="row">
                    <div class="col-md-6">
                        <h6 class="text-muted mb-3"><i class="bi bi-info-circle me-1"></i> Invoice Summary</h6>
                        <table class="table table-sm table-borderless mb-0">
                            <tbody>
                                <tr>
                                    <th class="w-25 text-muted">Customer</th>
                                    <td>
                                        @if ($invoice->customer)
                                            <a href="{{ route('admin.customers.show', $invoice->customer) }}" class="text-decoration-none">{{ $invoice->billing_name ?: $invoice->customer->full_name }}</a>
                                            @if ($invoice->billing_email ?: $invoice->customer->user?->email)
                                                <div class="text-muted small">{{ $invoice->billing_email ?: $invoice->customer->user?->email }}</div>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                @if ($invoice->customer_gstin ?: $invoice->customer?->tax_id)
                                    <tr><th class="text-muted">GSTIN</th><td>{{ $invoice->customer_gstin ?: $invoice->customer->tax_id }}</td></tr>
                                @endif
                                <tr><th class="text-muted">Subtotal</th><td class="text-end">₹{{ number_format((float) $invoice->amount, 2) }}</td></tr>
                                <tr><th class="text-muted">Tax</th><td class="text-end">₹{{ number_format((float) $invoice->tax, 2) }}</td></tr>
                                <tr><th class="text-muted">Discount</th><td class="text-end">-₹{{ number_format((float) $invoice->discount, 2) }}</td></tr>
                                @if ((float) $invoice->round_off !== 0.0)
                                    <tr><th class="text-muted">Round off</th><td class="text-end">{{ (float) $invoice->round_off < 0 ? '-' : '+' }}₹{{ number_format(abs((float) $invoice->round_off), 2) }}</td></tr>
                                @endif
                                <tr class="border-top"><th>Total</th><td class="text-end fw-bold">₹{{ number_format((float) $invoice->total, 2) }}</td></tr>
                                <tr><th class="text-muted">Paid</th><td class="text-end text-success">₹{{ number_format((float) ($invoice->paid_amount ?? 0), 2) }}</td></tr>
                                <tr>
                                    <th>Due</th>
                                    <td class="text-end fw-bold {{ $dueAmount > 0 ? 'text-danger' : 'text-success' }}">₹{{ number_format($dueAmount, 2) }}</td>
                                </tr>
                                <tr><th class="text-muted">Invoice date</th><td>{{ ($invoice->invoice_date ?? $invoice->created_at)?->format('M j, Y') ?? '—' }}</td></tr>
                                <tr><th class="text-muted">Due date</th><td class="{{ $isOverdue ? 'text-danger fw-bold' : '' }}">{{ $invoice->due_date?->format('M j, Y') ?? '—' }} @if ($isOverdue)<span class="badge text-bg-danger ms-1">Overdue</span>@endif</td></tr>
                                @if ($invoice->reference)
                                    <tr><th class="text-muted">Reference</th><td>{{ $invoice->reference }}</td></tr>
                                @endif
                                @if ($invoice->payment_terms)
                                    <tr><th class="text-muted">Payment terms</th><td>{{ $invoice->payment_terms }}</td></tr>
                                @endif
                                <tr><th class="text-muted">Created</th><td>{{ $invoice->created_at?->format('M j, Y H:i') ?? '—' }}</td></tr>
                                <tr><th class="text-muted">Status</th><td><x-adminlte.partials.status-badge :status="$invoice->status" /></td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted mb-3"><i class="bi bi-sticky me-1"></i> Notes &amp; Details</h6>
                        @if ($invoice->notes)
                            <div class="border rounded p-3 bg-body-tertiary mb-3">
                                <p class="mb-0" style="white-space: pre-wrap;">{{ $invoice->notes }}</p>
                            </div>
                        @else
                            <div class="text-center py-4 border rounded bg-body-tertiary mb-3">
                                <i class="bi bi-sticky text-muted" style="font-size: 1.5rem;"></i>
                                <p class="text-muted mb-0 mt-2">No notes.</p>
                            </div>
                        @endif
                        <div class="border rounded p-3">
                            <div class="row g-2 small">
                                <div class="col-6"><span class="text-muted">Invoice #</span><div class="fw-semibold">{{ $invoice->invoice_no }}</div></div>
                                <div class="col-6"><span class="text-muted">Order</span><div>{{ $invoice->order_id ? '#'.$invoice->order_id : '—' }}</div></div>
                                <div class="col-6"><span class="text-muted">Currency</span><div>INR</div></div>
                                <div class="col-6"><span class="text-muted">Updated</span><div>{{ $invoice->updated_at?->format('M j, Y H:i') ?? '—' }}</div></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </x-adminlte.partials.detail-tabs>
    </x-adminlte-card>
@stop
