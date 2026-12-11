<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PeriodCorrectionRequest;
use App\Services\Billing\PeriodCorrectionRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Correction-request workflow for invoices frozen by a financial period.
 *
 * Route contract: routes/admin/billing.php
 * Permission gates: invoices.edit for filing and cancelling (the store path
 * also asks the InvoicePolicy update ability), accounting.reopen_period for
 * approving, accounting.adjust for rejecting.
 *
 * The workflow itself lives in PeriodCorrectionRequestService; this
 * controller validates the posted form and turns the service result into a
 * message. An approval never edits the invoice: it re-opens the period so the
 * correction goes through the normal guarded edit path.
 */
class PeriodCorrectionRequestController extends Controller
{
    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        app(PeriodCorrectionRequestService::class)->request($invoice, $validated['reason'], $request->user());

        return back()->with('success', 'Correction request submitted.');
    }

    public function approve(Request $request, PeriodCorrectionRequest $correction): RedirectResponse
    {
        $validated = $request->validate([
            'decision_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        app(PeriodCorrectionRequestService::class)->approve(
            $correction,
            $request->user(),
            $validated['decision_reason'] ?? null,
        );

        return redirect()
            ->route('admin.financial-periods.index')
            ->with('success', 'Correction request approved; the period was re-opened.');
    }

    public function reject(Request $request, PeriodCorrectionRequest $correction): RedirectResponse
    {
        $validated = $request->validate([
            'decision_reason' => ['required', 'string', 'max:1000'],
        ]);

        app(PeriodCorrectionRequestService::class)->reject(
            $correction,
            $request->user(),
            $validated['decision_reason'],
        );

        return back()->with('success', 'Correction request rejected.');
    }

    public function cancel(Request $request, PeriodCorrectionRequest $correction): RedirectResponse
    {
        app(PeriodCorrectionRequestService::class)->cancel($correction, $request->user());

        return back()->with('success', 'Correction request cancelled.');
    }
}
