<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingAdjustment;
use App\Models\Invoice;
use App\Services\Billing\BillingAdjustmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Credit and debit note workflow on the admin invoice page.
 *
 * Route contract: routes/admin/billing.php
 * Permission gates: invoices.edit (through the InvoicePolicy update ability)
 *
 * The document arithmetic (GST, numbering, receivable settlement) lives in
 * BillingAdjustmentService; this controller only validates the posted form,
 * scopes the note to its invoice and turns the service result into a message.
 */
class InvoiceAdjustmentController extends Controller
{
    public function create(Invoice $invoice): View
    {
        $this->authorize('update', $invoice);

        $invoice->loadMissing(['items', 'customer.user']);

        return view('admin.invoices.adjustments.create', compact('invoice'));
    }

    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);

        $validated = $request->validate([
            'type' => ['required', 'in:credit,debit'],
            'adjustment_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:20'],
        ]);

        $this->authorize($validated['type'] === 'credit' ? 'creditNote' : 'debitNote', $invoice);

        app(BillingAdjustmentService::class)->create(
            $invoice,
            $validated['type'],
            [
                'adjustment_date' => $validated['adjustment_date'] ?? null,
                'reason' => $validated['reason'] ?? null,
            ],
            $validated['items'],
            $request->user()->id,
        );

        return redirect()
            ->route('admin.invoices.show', ['invoice' => $invoice, 'tab' => 'adjustments'])
            ->with('success', ucfirst($validated['type']).' note created.');
    }

    public function issue(Invoice $invoice, BillingAdjustment $adjustment): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize($adjustment->isCredit() ? 'creditNote' : 'debitNote', $invoice);

        abort_unless((int) $adjustment->invoice_id === (int) $invoice->id, 404);

        $issued = app(BillingAdjustmentService::class)->issue($adjustment, auth()->id());

        return back()->with('success', "Note {$issued->adjustment_no} issued.");
    }

    public function apply(Invoice $invoice, BillingAdjustment $adjustment): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize($adjustment->isCredit() ? 'creditNote' : 'debitNote', $invoice);

        abort_unless((int) $adjustment->invoice_id === (int) $invoice->id, 404);

        $service = app(BillingAdjustmentService::class);
        $actorId = auth()->id();

        if ($adjustment->isCredit()) {
            $applied = $service->applyCreditNote($adjustment, $actorId);

            $message = "Credit note {$applied->adjustment_no} applied: ₹".number_format((float) $applied->receivable_reduction, 2)
                .' applied to the invoice, ₹'.number_format((float) $applied->wallet_credit, 2).' credited to the customer wallet.';
        } else {
            $applied = $service->applyDebitNote($adjustment, $actorId);
            $linked = $applied->linkedInvoice;

            $message = $linked !== null
                ? "Debit note {$applied->adjustment_no} applied: supplementary invoice {$linked->invoice_no} created."
                : "Debit note {$applied->adjustment_no} applied.";
        }

        return back()->with('success', $message);
    }

    public function cancel(Request $request, Invoice $invoice, BillingAdjustment $adjustment): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize($adjustment->isCredit() ? 'creditNote' : 'debitNote', $invoice);

        abort_unless((int) $adjustment->invoice_id === (int) $invoice->id, 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        app(BillingAdjustmentService::class)->cancel($adjustment, $validated['reason'], $request->user()->id);

        return back()->with('success', 'Note cancelled.');
    }
}
