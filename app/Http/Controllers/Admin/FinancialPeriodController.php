<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\PeriodCorrectionRequest;
use App\Services\Billing\FinancialPeriodService;
use App\Services\Billing\JournalPostingService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Financial period administration.
 *
 * Route contract: routes/admin/billing.php
 * Permission gates: invoices.view for the list, accounting.close_period for
 * creating/locking/closing, accounting.reopen_period for unlocking/reopening.
 *
 * The list shows each period's status, how many invoices it holds and its
 * trial balance; the transitions drive the open -> locked -> closed machine in
 * FinancialPeriodService, which also writes the audit row for each move.
 */
class FinancialPeriodController extends Controller
{
    public function __construct(
        private readonly FinancialPeriodService $periods,
        private readonly JournalPostingService $journal,
    ) {}

    public function index(Request $request): View
    {
        $periods = FinancialPeriod::query()
            ->with('lockers')
            ->orderByDesc('start_date')
            ->get();

        $invoiceCounts = [];
        $trialBalances = [];

        foreach ($periods as $period) {
            $invoiceCounts[$period->id] = $this->invoiceCount($period);
            $trialBalances[$period->id] = $this->journal->trialBalanceBetween($period->start_date, $period->end_date);
        }

        // The decision queue: every request still waiting for an approve,
        // reject or cancel, the newest request first.
        $correctionRequests = PeriodCorrectionRequest::with(['invoice', 'period', 'requester'])
            ->where('status', PeriodCorrectionRequest::STATUS_PENDING)
            ->latest()
            ->get();

        return view('admin.financial-periods.index', compact('periods', 'invoiceCounts', 'trialBalances', 'correctionRequests'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        $period = $this->periods->ensureForDate(Carbon::create((int) $validated['year'], 4, 1));

        return redirect()
            ->route('admin.financial-periods.index')
            ->with('success', "Financial period {$period->name} is ready.");
    }

    public function lock(Request $request, FinancialPeriod $financialPeriod): RedirectResponse
    {
        return $this->transition($request, $financialPeriod, 'lock', 'locked');
    }

    public function unlock(Request $request, FinancialPeriod $financialPeriod): RedirectResponse
    {
        return $this->transition($request, $financialPeriod, 'unlock', 'unlocked');
    }

    public function close(Request $request, FinancialPeriod $financialPeriod): RedirectResponse
    {
        return $this->transition($request, $financialPeriod, 'close', 'closed');
    }

    public function reopen(Request $request, FinancialPeriod $financialPeriod): RedirectResponse
    {
        return $this->transition($request, $financialPeriod, 'reopen', 'reopened');
    }

    /**
     * Run one lifecycle transition with an optional reason.
     *
     * An invalid source status is a domain rejection, not a crash: the service
     * throws DomainException and the page explains it in a flash message.
     */
    private function transition(Request $request, FinancialPeriod $period, string $action, string $pastTense): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->periods->{$action}($period, $request->user(), $validated['reason'] ?? null);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Financial period {$period->name} {$pastTense}.");
    }

    /**
     * Invoices whose document date falls in the period; an undated invoice
     * counts by when it was raised.
     */
    private function invoiceCount(FinancialPeriod $period): int
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        return Invoice::query()
            ->where(function (Builder $query) use ($start, $end): void {
                $query
                    ->where(function (Builder $query) use ($start, $end): void {
                        $query->whereNotNull('invoice_date')->whereBetween('invoice_date', [$start, $end]);
                    })
                    ->orWhere(function (Builder $query) use ($start, $end): void {
                        $query->whereNull('invoice_date')->whereBetween('created_at', [$start.' 00:00:00', $end.' 23:59:59']);
                    });
            })
            ->count();
    }
}
