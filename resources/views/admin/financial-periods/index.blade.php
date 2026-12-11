@extends('adminlte::page')

@section('title', 'Financial Periods')

@section('content_header')
    <x-ui.page-header
        title="Financial Periods"
        subtitle="Accounting periods, their trial balance, and the lock that freezes billing"
        :breadcrumbs="[
            ['label' => __('adminlte.home'), 'url' => url('/')],
            ['label' => 'Financial periods', 'active' => true],
        ]"
    />
@stop

@section('content')
    <x-adminlte.partials.flash-alert />

    <div class="alert alert-info d-flex align-items-start gap-2">
        <i class="bi bi-lock-fill mt-1" aria-hidden="true"></i>
        <div>
            <strong>Locking a period freezes billing.</strong>
            While a period is locked or closed, invoices dated inside it cannot be edited financially:
            amounts, items, dates and status moves are blocked. Only a user holding
            <code>accounting.reopen_period</code> can still make corrections. Closing a locked period
            is the final step; reopening a closed period returns it to locked, not open.
        </div>
    </div>

    @can('accounting.close_period')
        <x-adminlte-card icon="bi bi-calendar-plus" title="Add financial year" class="mb-3">
            <form method="POST" action="{{ route('admin.financial-periods.store') }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-sm-4 col-md-3">
                    <label for="year" class="form-label small text-muted mb-1">Financial year (starts April 1)</label>
                    <input type="number" name="year" id="year" min="2000" max="2100" required
                        value="{{ old('year', now()->month >= 4 ? now()->year : now()->year - 1) }}"
                        class="form-control form-control-sm @error('year') is-invalid @enderror">
                    @error('year')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-lg me-1"></i> Create period
                    </button>
                </div>
                <div class="col-12">
                    <p class="text-muted small mb-0">
                        Creates the April–March period for that year. Posting the same year twice is a no-op.
                    </p>
                </div>
            </form>
        </x-adminlte-card>
    @endcan

    <x-adminlte-card icon="bi bi-lock" title="Pending correction requests" class="mb-3">
        @if ($correctionRequests->isEmpty())
            <x-adminlte.partials.empty-state
                icon="bi bi-check2-circle"
                title="No pending correction requests"
                message="Requests to correct invoices in locked or closed periods appear here for a decision."
            />
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Period</th>
                            <th>Requested by</th>
                            <th>Reason</th>
                            <th>Created</th>
                            <th class="text-end">Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($correctionRequests as $correctionRequest)
                            <tr>
                                <td>
                                    @if ($correctionRequest->invoice)
                                        <a href="{{ route('admin.invoices.show', $correctionRequest->invoice) }}" class="text-decoration-none fw-semibold">
                                            {{ $correctionRequest->invoice->invoice_no }}
                                        </a>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td>{{ $correctionRequest->period?->name ?? '—' }}</td>
                                <td>{{ $correctionRequest->requester?->full_name ?? 'Unknown' }}</td>
                                <td class="small" style="max-width: 18rem;">{{ $correctionRequest->reason }}</td>
                                <td class="text-muted small">{{ $correctionRequest->created_at?->format('M j, Y H:i') ?? '—' }}</td>
                                <td>
                                    <div class="d-flex flex-column gap-1" style="min-width: 16rem;">
                                        @can('accounting.reopen_period')
                                            <form method="POST" action="{{ route('admin.period-correction-requests.approve', $correctionRequest) }}" class="d-flex gap-1">
                                                @csrf
                                                <input type="text" name="decision_reason" maxlength="1000" class="form-control form-control-sm"
                                                    placeholder="Decision reason (optional)" aria-label="Approval reason for request {{ $correctionRequest->id }}">
                                                <button type="submit" class="btn btn-sm btn-outline-success text-nowrap">
                                                    <i class="bi bi-check2 me-1"></i> Approve
                                                </button>
                                            </form>
                                        @endcan
                                        @can('accounting.adjust')
                                            <form method="POST" action="{{ route('admin.period-correction-requests.reject', $correctionRequest) }}" class="d-flex gap-1">
                                                @csrf
                                                <input type="text" name="decision_reason" maxlength="1000" class="form-control form-control-sm" required
                                                    placeholder="Reason (required)" aria-label="Rejection reason for request {{ $correctionRequest->id }}">
                                                <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">
                                                    <i class="bi bi-x-circle me-1"></i> Reject
                                                </button>
                                            </form>
                                        @endcan
                                        @can('invoices.edit')
                                            <form method="POST" action="{{ route('admin.period-correction-requests.cancel', $correctionRequest) }}">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-secondary">
                                                    <i class="bi bi-x-lg me-1"></i> Cancel request
                                                </button>
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-adminlte-card>

    <x-adminlte-card icon="bi bi-calendar-range" title="Periods">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Period</th>
                        <th>Status</th>
                        <th class="text-end">Invoices</th>
                        <th>Trial balance</th>
                        <th>Locked / closed</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($periods as $period)
                        @php
                            $balance = $trialBalances[$period->id] ?? null;
                            $canClose = auth()->user()?->can('accounting.close_period') ?? false;
                            $canReopen = auth()->user()?->can('accounting.reopen_period') ?? false;
                            // The first applicable transition is the form's default
                            // action, so pressing Enter in the reason field is safe.
                            $primaryAction = match (true) {
                                $period->isOpen() && $canClose => 'lock',
                                $period->isLocked() && $canClose => 'close',
                                $period->isLocked() && $canReopen => 'unlock',
                                $period->isClosed() && $canReopen => 'reopen',
                                default => null,
                            };
                        @endphp
                        <tr>
                            <td>
                                <div class="fw-semibold">{{ $period->name }}</div>
                                <div class="small text-muted">
                                    {{ $period->start_date->format('M j, Y') }} – {{ $period->end_date->format('M j, Y') }}
                                </div>
                            </td>
                            <td>
                                <x-adminlte.partials.status-badge
                                    :status="$period->status"
                                    :map="[
                                        \App\Models\FinancialPeriod::STATUS_OPEN => 'success',
                                        \App\Models\FinancialPeriod::STATUS_LOCKED => 'warning',
                                        \App\Models\FinancialPeriod::STATUS_CLOSED => 'secondary',
                                    ]"
                                />
                            </td>
                            <td class="text-end grid-numeric">{{ number_format($invoiceCounts[$period->id] ?? 0) }}</td>
                            <td>
                                @if ($balance !== null)
                                    <div class="small d-grid gap-1" style="min-width: 15rem;">
                                        <div class="d-flex justify-content-between gap-3">
                                            <span class="text-muted">Opening</span>
                                            <span class="grid-numeric">₹{{ number_format($balance['opening_debit'], 2) }} Dr · ₹{{ number_format($balance['opening_credit'], 2) }} Cr</span>
                                        </div>
                                        <div class="d-flex justify-content-between gap-3">
                                            <span class="text-muted">Period</span>
                                            <span class="grid-numeric">₹{{ number_format($balance['period_debit'], 2) }} Dr · ₹{{ number_format($balance['period_credit'], 2) }} Cr</span>
                                        </div>
                                        <div class="d-flex justify-content-between gap-3">
                                            <span class="text-muted">Closing</span>
                                            <span class="grid-numeric fw-semibold">₹{{ number_format($balance['closing_debit'], 2) }} Dr · ₹{{ number_format($balance['closing_credit'], 2) }} Cr</span>
                                        </div>
                                        <div>
                                            <span class="badge text-bg-{{ $balance['balanced'] ? 'success' : 'danger' }}">
                                                {{ $balance['balanced'] ? 'Balanced' : 'Unbalanced' }}
                                            </span>
                                        </div>
                                    </div>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($period->locked_at || $period->closed_at)
                                    @if ($period->locked_at)
                                        <div class="small">Locked by {{ $period->lockers?->name ?? 'unknown' }}</div>
                                        <div class="small text-muted">{{ $period->locked_at->format('M j, Y H:i') }}</div>
                                    @endif
                                    @if ($period->closed_at)
                                        <div class="small">Closed</div>
                                        <div class="small text-muted">{{ $period->closed_at->format('M j, Y H:i') }}</div>
                                    @endif
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @if ($primaryAction !== null)
                                    <form method="POST" action="{{ route('admin.financial-periods.'.$primaryAction, $period) }}" class="d-flex flex-column align-items-end gap-1">
                                        @csrf
                                        <input type="text" name="reason" maxlength="1000"
                                            class="form-control form-control-sm" style="min-width: 11rem;"
                                            placeholder="Reason (optional)" aria-label="Reason for the period transition">
                                        <div class="d-flex flex-wrap gap-1 justify-content-end">
                                            @if ($period->isOpen() && $canClose)
                                                <button type="submit" formaction="{{ route('admin.financial-periods.lock', $period) }}" class="btn btn-sm btn-outline-warning">
                                                    <i class="bi bi-lock me-1"></i> Lock
                                                </button>
                                            @elseif ($period->isLocked())
                                                @if ($canClose)
                                                    <button type="submit" formaction="{{ route('admin.financial-periods.close', $period) }}" class="btn btn-sm btn-outline-secondary">
                                                        <i class="bi bi-archive me-1"></i> Close
                                                    </button>
                                                @endif
                                                @if ($canReopen)
                                                    <button type="submit" formaction="{{ route('admin.financial-periods.unlock', $period) }}" class="btn btn-sm btn-outline-success">
                                                        <i class="bi bi-unlock me-1"></i> Unlock
                                                    </button>
                                                @endif
                                            @elseif ($period->isClosed() && $canReopen)
                                                <button type="submit" formaction="{{ route('admin.financial-periods.reopen', $period) }}" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-arrow-counterclockwise me-1"></i> Reopen
                                                </button>
                                            @endif
                                        </div>
                                    </form>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-ui.empty-table-row
                            :col-span="6"
                            icon="bi bi-calendar-range"
                            title="No financial periods yet"
                            message="Create a financial year to start tracking its trial balance."
                        />
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-adminlte-card>
@stop
