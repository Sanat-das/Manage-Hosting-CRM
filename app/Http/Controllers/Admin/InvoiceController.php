<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\EInvoiceDriver;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\InvoiceRequest;
use App\Models\ActivityLog;
use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\FinancialPeriodService;
use App\Services\Billing\InvoiceTransferService;
use App\Services\Billing\InvoiceVersionRecorder;
use App\Services\Exports\CsvStreamService;
use App\Services\InvoiceEmailService;
use App\Services\PdfLogService;
use App\Support\AppSettings;
use App\Support\Audit\AuditRecorder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin invoice management.
 *
 * Route contract: routes/admin/billing.php
 * Permission gates: invoices.view / invoices.create / invoices.edit
 */
class InvoiceController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly BillingService $billing,
        private readonly PdfLogService $pdfLog,
        private readonly InvoiceEmailService $invoiceEmails,
        private readonly AuditRecorder $audit,
    ) {}

    public function index(Request $request): View|StreamedResponse
    {
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');

        $query = Invoice::query()
            ->with(['customer.user'])
            ->when($status !== '' && $status !== null, fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($q2) use ($search) {
                    $q2->where('invoice_no', 'like', "%{$search}%")
                        ->orWhereHas('customer.user', fn ($u) => $u->where('email', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%"));
                });
            })
            ->gridSort([
                'invoice_no' => 'invoice_no',
                'customer' => fn (Builder $q, string $dir) => $q->orderBy(Customer::select('company')->whereColumn('customers.id', 'invoices.customer_id'), $dir),
                'amount' => 'amount',
                'tax' => 'tax',
                'total' => 'total',
                'paid_amount' => 'paid_amount',
                'status' => 'status',
                'due_date' => 'due_date',
                'created_at' => 'created_at',
            ])
            ->orderByDesc('id');

        if ($request->query('export') === 'csv') {
            $filename = 'invoices-'.now()->format('Y-m-d_His').'.csv';
            $csvHeaders = ['Invoice #', 'Customer', 'Email', 'Company', 'Amount', 'Tax', 'Total', 'Paid Amount', 'Status', 'Due Date', 'Created At'];

            /** @var CsvStreamService $csv */
            $csv = app(CsvStreamService::class);

            return $csv->stream($filename, $csvHeaders, function ($handle) use ($query): void {
                $query->chunk(500, function ($invoices) use ($handle): void {
                    foreach ($invoices as $invoice) {
                        fputcsv($handle, [
                            $invoice->invoice_no,
                            $invoice->customer?->full_name ?? '',
                            $invoice->customer?->user?->email ?? '',
                            $invoice->customer?->company ?? '',
                            number_format((float) $invoice->amount, 2, '.', ''),
                            number_format((float) $invoice->tax, 2, '.', ''),
                            number_format((float) $invoice->total, 2, '.', ''),
                            number_format((float) ($invoice->paid_amount ?? 0), 2, '.', ''),
                            $invoice->status,
                            $invoice->due_date?->format('Y-m-d') ?? '',
                            $invoice->created_at?->format('Y-m-d H:i:s') ?? '',
                        ]);
                    }
                });
            });
        }

        $invoices = $query->paginate(self::PER_PAGE)->withQueryString();

        $statuses = Invoice::STATUS_LABELS;
        $stats = Invoice::query()->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status');

        return view('admin.invoices.index', compact('invoices', 'search', 'status', 'statuses', 'stats'));
    }

    public function create(Request $request): View
    {
        // Preselect the customer when arriving from the customer profile
        // ("New Invoice" quick action): flash the query value so old() picks it up.
        if ($customerId = $request->query('customer_id')) {
            $request->flashOnly('customer_id');
        }

        $customers = Customer::with('user')->orderBy('id')->get();

        return view('admin.invoices.create', compact('customers'));
    }

    public function store(InvoiceRequest $request): RedirectResponse
    {
        $this->authorize('create', Invoice::class);

        $validated = $request->validated();

        $items = collect($validated['items'])->map(fn ($item) => [
            'description' => $item['description'],
            'quantity' => (int) $item['quantity'],
            'unit_price' => (float) $item['unit_price'],
            'total' => (float) $item['quantity'] * (float) $item['unit_price'],
            'hsn_sac_code' => $item['hsn_sac_code'] ?? null,
            'tax_rate_override' => $item['tax_rate_override'] ?? null,
        ])->toArray();

        // The header amount is derived from the line items, never posted by
        // the browser: two sources of truth let a stored invoice disagree with
        // its own lines, and the first edit then changed the total silently.
        $amount = round(array_sum(array_column($items, 'total')), 2);
        $discount = (float) ($validated['discount'] ?? 0);

        $invoiceData = [
            'customer_id' => $validated['customer_id'],
            'amount' => $amount,
            'discount' => $discount,
            'status' => $validated['status'],
            'due_date' => $validated['due_date'] ?? $this->defaultDueDate(),
            'notes' => $validated['notes'] ?? null,
        ];

        // The stated round-off only travels when the form sent one; an empty
        // field means no adjustment and the column default (0) applies.
        if (($validated['round_off'] ?? null) !== null) {
            $invoiceData['round_off'] = $validated['round_off'];
        }

        foreach (['invoice_date', 'payment_terms', 'reference', 'remarks'] as $field) {
            if (($validated[$field] ?? null) !== null) {
                $invoiceData[$field] = $validated[$field];
            }
        }

        $invoice = $this->billing->createWithItems(
            $invoiceData,
            $items,
            $validated['place_of_supply_code'] ?? $this->billing->resolvePlaceOfSupply((int) $validated['customer_id'])
        );

        $this->audit->activity(
            'invoice.created',
            customer: $invoice->customer,
            metadata: ['invoice' => $this->auditSnapshot($invoice)],
            description: "Invoice {$invoice->invoice_no} created",
            subject: $invoice,
        );

        return redirect()
            ->route('admin.invoices.show', $invoice)
            ->with('success', "Invoice {$invoice->invoice_no} created.");
    }

    public function show(Invoice $invoice): View
    {
        $invoice->load(['customer.user', 'items', 'payments']);
        $gstBreakdown = $invoice->gst_breakdown;
        $customers = Customer::with('user')->orderBy('id')->get();
        $adjustments = BillingAdjustment::where('invoice_id', $invoice->id)->with('linkedInvoice')->orderByDesc('id')->get();

        // The period the document date falls in decides whether the invoice is
        // frozen: a locked or closed one turns direct edits away and offers the
        // correction-request path instead.
        $date = $invoice->invoice_date ?? $invoice->created_at;
        $period = $date !== null ? app(FinancialPeriodService::class)->forDate($date) : null;
        $periodLocked = $period !== null && ! $period->isOpen();

        return view('admin.invoices.show', compact('invoice', 'gstBreakdown', 'customers', 'adjustments', 'period', 'periodLocked'));
    }

    /**
     * Reassign an invoice to another customer.
     *
     * The document, its payment allocations and its unused overpayment credit
     * move together (see InvoiceTransferService); payments themselves are
     * never rewritten. A ValidationException from the service redirects back
     * with its field errors.
     */
    public function transfer(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize('changeCustomer', $invoice);

        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'move_credit' => ['nullable', 'boolean'],
        ]);

        $customer = Customer::findOrFail((int) $validated['customer_id']);

        $result = app(InvoiceTransferService::class)->transfer(
            $invoice,
            $customer,
            $validated['reason'],
            $request->user(),
            $request->has('move_credit') ? $request->boolean('move_credit') : true,
        );

        $creditMessage = $result['credit_moved'] > 0
            ? ' Overpayment credit moved: ₹'.number_format($result['credit_moved'], 2).'.'
            : ' No overpayment credit moved.';

        return redirect()
            ->route('admin.invoices.show', $result['invoice'])
            ->with('success', "Invoice {$result['invoice']->invoice_no} transferred to {$customer->full_name}.".$creditMessage);
    }

    public function edit(Invoice $invoice): View
    {
        $invoice->load('items', 'customer.user');

        return view('admin.invoices.edit', [
            'invoice' => $invoice,
            'locked' => ! $invoice->isFinanciallyEditable() || $invoice->isGstLocked(),
            'editableStatuses' => $invoice->editableStatusTransitions(),
            'submittedItems' => $this->submittedItems(),
            'lastEdit' => $this->lastEdit($invoice),
        ]);
    }

    /**
     * The line rows the form shows after a failed validation: what was
     * submitted, so a line the admin added is not silently dropped on the
     * way back.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function submittedItems(): ?array
    {
        $items = session()->getOldInput('items');

        if (! is_array($items) || $items === []) {
            return null;
        }

        return array_values($items);
    }

    /**
     * Who last touched this invoice, and when — the audit trail read back.
     */
    private function lastEdit(Invoice $invoice): ?string
    {
        $log = ActivityLog::query()
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->id)
            ->whereIn('action', ['invoice.updated', 'invoice.created'])
            ->latest('id')
            ->first();

        if ($log === null) {
            return null;
        }

        $actor = $log->user_id !== null ? User::find($log->user_id) : null;
        $name = $actor?->name ?? 'Someone';

        return trim($name.' · '.$log->created_at?->format('j M Y, H:i'));
    }

    public function update(InvoiceRequest $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);

        $previousStatus = $invoice->status;
        $before = $this->auditSnapshot($invoice);

        $hasFinancialInput = $request->has('items') || $request->has('discount') || $request->has('round_off');

        // Terminal invoices, GST-locked ones, and edits that touch no money,
        // keep the document-only path: amounts stay frozen.
        if ($invoice->isGstLocked() || ! $invoice->requiresSettlementPath($hasFinancialInput)) {
            $validated = $request->validated();

            $payload = [];

            if (array_key_exists('status', $validated)) {
                $payload['status'] = $validated['status'];
            }

            if (array_key_exists('notes', $validated)) {
                $payload['notes'] = $validated['notes'];
            }

            // A blank due date must never be written: the column is NOT NULL.
            // An absent field keeps the stored date; a cleared one falls back
            // to the payment term.
            $payload['due_date'] = $validated['due_date']
                ?? $invoice->due_date?->toDateString()
                ?? $this->defaultDueDate();

            // Document fields stay editable once money moved. A blank invoice
            // date falls back to the stored one and is never written as null.
            foreach (['billing_name', 'billing_email', 'billing_address', 'shipping_address', 'customer_gstin', 'payment_terms', 'reference', 'remarks'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $payload[$field] = $validated[$field];
                }
            }

            if (array_key_exists('invoice_date', $validated)) {
                $invoiceDate = $validated['invoice_date'] ?? $invoice->invoice_date?->toDateString();

                if ($invoiceDate !== null) {
                    $payload['invoice_date'] = $invoiceDate;
                }
            }

            // Financial history: the header edit and its version commit
            // together, so a failure can never leave one without the other.
            $versionRecorder = app(InvoiceVersionRecorder::class);
            $versionBefore = $versionRecorder->snapshot($invoice);

            DB::transaction(function () use ($invoice, $payload, $previousStatus, $validated, $versionRecorder, $versionBefore): void {
                $invoice->update($payload);

                $changeType = $invoice->status !== $previousStatus
                    ? InvoiceVersionRecorder::TYPE_STATUS_CHANGED
                    : InvoiceVersionRecorder::TYPE_EDITED;

                $versionRecorder->record(
                    $invoice->fresh(),
                    $changeType,
                    $versionBefore,
                    $validated['edit_reason'] ?? 'Invoice updated',
                    auth()->id(),
                );
            });

            $this->rewindScheduleIfVoided($invoice, $previousStatus);
            $this->auditEdit($invoice, $before);

            return redirect()
                ->route('admin.invoices.show', $invoice)
                ->with('success', 'Invoice updated.');
        }

        // A settlement edit rewrites the amounts of an invoice that already
        // holds money, so it is gated apart from the ordinary edit above.
        if ($invoice->hasPayments()) {
            $this->authorize('editPaid', $invoice);
        }

        $validated = $request->validated();

        // The lines are optional on a paid invoice (a discount-only edit):
        // when they are absent the stored ones are kept, so an edit that did
        // not mention the lines never wipes them.
        if (array_key_exists('items', $validated)) {
            $items = collect($validated['items'])->map(function (array $item) {
                $line = [
                    'description' => $item['description'],
                    'quantity' => (int) $item['quantity'],
                    'unit_price' => (float) $item['unit_price'],
                    'total' => (float) $item['quantity'] * (float) $item['unit_price'],
                ];

                if (isset($item['id']) && $item['id'] !== '') {
                    $line['id'] = (int) $item['id'];
                }

                // Present means the admin posted the field: ConvertEmptyStringsToNull
                // turns a cleared one into an explicit null, which must clear the
                // stored code. An absent key inherits it downstream.
                if (array_key_exists('hsn_sac_code', $item)) {
                    $line['hsn_sac_code'] = $item['hsn_sac_code'];
                }

                // Same contract for the rate override: a posted key wins,
                // including the explicit null of a cleared field; an absent
                // key is inherited by carryForwardLineDetails.
                if (array_key_exists('tax_rate_override', $item)) {
                    $line['tax_rate_override'] = $item['tax_rate_override'];
                }

                return $line;
            })->toArray();
        } else {
            $items = $invoice->items->map(fn ($item) => [
                'id' => $item->id,
                'description' => $item->description,
                'hsn_sac_code' => $item->hsn_sac_code,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total' => (float) $item->total,
            ])->all();
        }

        // A changed per-line rate override moves the invoice's tax state, so
        // it is gated apart from the ordinary edit. Re-posting the stored
        // value (the form always sends it back) is not a change.
        if ($this->changesLineTax($items, $invoice)) {
            $this->authorize('changeTax', $invoice);
        }

        $amount = round(array_sum(array_column($items, 'total')), 2);

        // An absent discount field keeps the stored one; a posted one (even a
        // cleared one) replaces it.
        $discount = array_key_exists('discount', $validated)
            ? (float) $validated['discount']
            : (float) $invoice->discount;

        $invoiceData = [
            'amount' => $amount,
            'discount' => $discount,
            'status' => $validated['status'] ?? $invoice->status,
            'due_date' => $validated['due_date']
                ?? $invoice->due_date?->toDateString()
                ?? $this->defaultDueDate(),
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $invoice->notes,
        ];

        // Same contract for the round-off: absent keeps the stored value, a
        // posted one replaces it.
        if (array_key_exists('round_off', $validated)) {
            $invoiceData['round_off'] = $validated['round_off'];
        }

        foreach (['billing_name', 'billing_email', 'billing_address', 'shipping_address', 'customer_gstin', 'payment_terms', 'reference', 'remarks'] as $field) {
            if (array_key_exists($field, $validated)) {
                $invoiceData[$field] = $validated[$field];
            }
        }

        // A blank invoice date keeps the stored one; null is never written.
        if (($validated['invoice_date'] ?? null) !== null) {
            $invoiceData['invoice_date'] = $validated['invoice_date'];
        }

        $placeOfSupply = $validated['place_of_supply_code'] ?? $this->billing->resolvePlaceOfSupply((int) $invoice->customer_id);

        // "Preview impact" runs the same preparation and tax engine as the
        // save, but only projects the result: nothing is written, so the admin
        // can review the numbers before committing them.
        if ($request->boolean('_preview')) {
            $impact = $this->billing->previewWithItems($invoice, $invoiceData, $items, $placeOfSupply);

            return redirect()
                ->route('admin.invoices.edit', $invoice)
                ->withInput()
                ->with('impact', $impact);
        }

        $invoice = $this->billing->updateWithItems(
            $invoice,
            $invoiceData,
            $items,
            $placeOfSupply,
            $validated['edit_reason'] ?? null
        );

        $this->rewindScheduleIfVoided($invoice, $previousStatus);
        $this->auditEdit($invoice, $before);

        return redirect()
            ->route('admin.invoices.show', $invoice)
            ->with('success', "Invoice {$invoice->invoice_no} updated.");
    }

    /**
     * Whether the posted lines would change any stored line's effective tax
     * rate override.
     *
     * The edit form posts every line's override back, so only a real
     * difference is gated: setting, changing or clearing one needs
     * invoice.change_tax, while an unchanged value stays an ordinary edit.
     *
     * @param  array<int, array<string, mixed>>  $postedItems
     */
    private function changesLineTax(array $postedItems, Invoice $invoice): bool
    {
        $stored = $invoice->items()->get()->keyBy('id');

        foreach ($postedItems as $item) {
            if (! is_array($item) || ! array_key_exists('tax_rate_override', $item)) {
                continue;
            }

            $storedLine = isset($item['id']) && $item['id'] !== ''
                ? $stored->get((int) $item['id'])
                : null;

            $before = $storedLine?->tax_rate_override !== null ? (float) $storedLine->tax_rate_override : null;
            $after = $item['tax_rate_override'] !== null ? (float) $item['tax_rate_override'] : null;

            if (abs((float) $before - (float) $after) > 0.0001 || ($before === null) !== ($after === null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write the audit row for an invoice edit: who changed it, and what the
     * money fields were before and after.
     */
    private function auditEdit(Invoice $invoice, array $before): void
    {
        $this->audit->activity(
            'invoice.updated',
            customer: $invoice->customer,
            metadata: [
                'before' => $before,
                'after' => $this->auditSnapshot($invoice->fresh()),
            ],
            description: "Invoice {$invoice->invoice_no} updated",
            subject: $invoice,
        );
    }

    /**
     * The money fields of an invoice, for the audit trail.
     *
     * @return array<string, mixed>
     */
    private function auditSnapshot(Invoice $invoice): array
    {
        return [
            'status' => $invoice->status,
            'amount' => (float) $invoice->amount,
            'tax' => (float) $invoice->tax,
            'discount' => (float) $invoice->discount,
            'total' => (float) $invoice->total,
            'due_date' => $invoice->due_date?->toDateString(),
            'invoice_date' => $invoice->invoice_date?->format('Y-m-d'),
            'customer_gstin' => $invoice->customer_gstin,
            'place_of_supply_code' => $invoice->place_of_supply_code,
            'reference' => $invoice->reference,
            'lines' => $invoice->items()->count(),
        ];
    }

    /**
     * A void or a cancellation hands the billed period back: the renewal
     * engine advanced the service's billing schedule when it issued the
     * invoice, and an invoice that never stands should not keep the period.
     */
    private function rewindScheduleIfVoided(Invoice $invoice, string $previousStatus): void
    {
        if ($invoice->status === $previousStatus) {
            return;
        }

        if (! in_array($invoice->status, [Invoice::STATUS_VOID, Invoice::STATUS_CANCELLED], true)) {
            return;
        }

        // Money was taken against this invoice: handing the period back would
        // bill it a second time while the payment rows remain.
        if ((float) ($invoice->paid_amount ?? 0) > 0) {
            return;
        }

        $this->billing->rewindBillingSchedule($invoice);
    }

    /**
     * The due date a new invoice gets when the form leaves it blank: the
     * configured payment term. The column is NOT NULL, so an invoice without
     * a due date cannot exist.
     */
    private function defaultDueDate(): string
    {
        $days = max(0, (int) AppSettings::get('due_days', '7'));

        return now()->addDays($days)->toDateString();
    }

    /**
     * Record a payment directly against an invoice from the invoice page.
     *
     * Reuses the shared billing engine (recordPayment) so partial, full and
     * overpayment flows behave exactly like the standalone payment form; the
     * user is returned to the invoice instead of the payments index.
     */
    public function storePayment(Request $request, Invoice $invoice): RedirectResponse
    {
        if (in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID, Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED], true)) {
            return back()->withErrors(['payment' => 'Payments cannot be recorded against a paid, void or cancelled invoice.']);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'string', 'max:50'],
            'transaction_id' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->billing->recordPayment(
            $invoice->id,
            (float) $validated['amount'],
            $validated['method'],
            $validated['transaction_id'] ?? ''
        );

        $message = match ($result['status']) {
            'overpaid' => "Payment recorded. Overpayment of {$result['overpayment']} credited to customer.",
            'paid' => 'Invoice fully paid.',
            default => "Payment recorded. Remaining due: {$result['remaining_due']}",
        };

        return redirect()
            ->route('admin.invoices.show', $invoice)
            ->with('success', $message);
    }

    /**
     * Email the invoice to the customer from the invoice page.
     *
     * A paid invoice is emailed with the payment_received receipt template
     * (which attaches the PDF); every other sendable status uses invoice_created.
     * A draft invoice is flipped to 'sent' so the status reflects that the
     * customer has been notified; re-sending an already-sent/overdue invoice
     * emails again without changing its status. Re-sending a paid invoice does
     * not change its status; void, cancelled and refunded invoices cannot be
     * emailed.
     */
    public function send(Invoice $invoice): RedirectResponse
    {
        if (in_array($invoice->status, [Invoice::STATUS_VOID, Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED], true)) {
            return back()->withErrors(['send' => 'A void, cancelled or refunded invoice cannot be emailed.']);
        }

        $templateName = $invoice->status === Invoice::STATUS_PAID ? 'payment_received' : 'invoice_created';

        if (! $this->invoiceEmails->send($invoice, $templateName, bypassMatrix: true)) {
            return back()->withErrors(['send' => 'Invoice email skipped: no active "'.$templateName.'" template or no customer email on file.']);
        }

        // Status only flips once the email was actually dispatched, so a
        // failed send never marks the invoice as notified. The flip and its
        // version commit together; a resend changes nothing and records
        // nothing.
        if ($invoice->isDraft()) {
            $versionRecorder = app(InvoiceVersionRecorder::class);
            $versionBefore = $versionRecorder->snapshot($invoice);

            DB::transaction(function () use ($invoice, $versionRecorder, $versionBefore): void {
                $invoice->update(['status' => Invoice::STATUS_SENT]);

                $versionRecorder->record(
                    $invoice->fresh(),
                    InvoiceVersionRecorder::TYPE_STATUS_CHANGED,
                    $versionBefore,
                    'Invoice sent',
                    auth()->id(),
                );
            });
        }

        return redirect()
            ->route('admin.invoices.show', $invoice)
            ->with('success', "Invoice {$invoice->invoice_no} sent to the customer.");
    }

    public function refund(Request $request, Invoice $invoice): RedirectResponse
    {
        // A partial refund would mark the invoice refunded while the unpaid
        // remainder silently disappears from reminders and reporting.
        if (! $invoice->isFullyPaid()) {
            return back()->withErrors(['refund' => 'Only fully paid invoices can be refunded.']);
        }
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->billing->refund($invoice, $validated['reason'] ?? null);

        return redirect()
            ->route('admin.invoices.show', $invoice)
            ->with('success', "Invoice {$invoice->invoice_no} marked refunded.");
    }

    /**
     * Record an IRN obtained from the IRP portal against the invoice.
     *
     * The driver normalizes the payload and persists nothing; writing the
     * statutory columns onto the invoice is this method's job. Only those
     * columns move — the money fields are untouched.
     */
    public function recordEInvoice(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize('changeTax', $invoice);

        $validated = $request->validate([
            'irn' => ['required', 'string', 'max:64'],
            'ack_no' => ['nullable', 'string', 'max:20'],
            'ack_date' => ['nullable', 'date'],
            'qr_code' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($invoice->hasGeneratedIrn()) {
            return back()->withInput()->withErrors(['irn' => 'This invoice already has a generated IRN. Cancel it before recording a new one.']);
        }

        if (in_array($invoice->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID, Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED], true)) {
            return back()->withInput()->withErrors(['irn' => 'An IRN cannot be recorded for a draft, void, cancelled or refunded invoice.']);
        }

        $result = app(EInvoiceDriver::class)->generate($invoice, $validated);

        DB::transaction(function () use ($invoice, $result): void {
            $invoice->update([
                'irn' => $result['irn'],
                'ack_no' => $result['ack_no'] ?? null,
                'ack_date' => $result['ack_date'] ?? null,
                'qr_code' => $result['qr_code'] ?? null,
                'irn_status' => 'generated',
                'irn_generated_at' => now(),
            ]);

            $this->audit->activity(
                'invoice.e_invoice_recorded',
                customer: $invoice->customer,
                metadata: ['invoice_no' => $invoice->invoice_no, 'irn' => $result['irn']],
                description: "IRN recorded for invoice {$invoice->invoice_no}",
                subject: $invoice,
            );
        });

        return back()->with('success', 'IRN recorded.');
    }

    /**
     * Cancel the invoice's IRN through the driver.
     *
     * The IRP allows cancellation for 24 hours after generation; after that
     * the document is corrected with a credit note or a void-and-reissue.
     */
    public function cancelEInvoice(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize('changeTax', $invoice);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        if (! $invoice->hasGeneratedIrn()) {
            return back()->withInput()->withErrors(['reason' => 'This invoice has no generated IRN to cancel.']);
        }

        $generatedAt = $invoice->irn_generated_at;

        if ($generatedAt !== null && now()->greaterThan($generatedAt->copy()->addHours(24))) {
            return back()->withInput()->withErrors(['reason' => 'The IRN cancellation window has closed. Raise a credit note or void and reissue the invoice instead.']);
        }

        app(EInvoiceDriver::class)->cancel($invoice, $validated['reason']);

        DB::transaction(function () use ($invoice, $validated): void {
            $invoice->update([
                'irn_status' => 'cancelled',
                'irn_cancelled_at' => now(),
                'irn_cancel_reason' => $validated['reason'],
            ]);

            $this->audit->activity(
                'invoice.e_invoice_cancelled',
                customer: $invoice->customer,
                metadata: ['invoice_no' => $invoice->invoice_no, 'irn' => $invoice->irn, 'reason' => $validated['reason']],
                description: "IRN cancelled for invoice {$invoice->invoice_no}",
                subject: $invoice,
            );
        });

        return back()->with('success', 'IRN cancelled.');
    }

    /**
     * Record the invoice's place in the GSTR-1 return.
     *
     * This is a record of what was filed, not a tax computation: only the
     * reporting columns move.
     */
    public function recordGstr1(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $this->authorize('changeTax', $invoice);

        $validated = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'status' => ['required', 'string', 'in:reported,filed'],
        ]);

        if (in_array($invoice->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID, Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED], true)) {
            return back()->withInput()->withErrors(['period' => 'A GSTR-1 entry cannot be recorded for a draft, void, cancelled or refunded invoice.']);
        }

        DB::transaction(function () use ($invoice, $validated): void {
            $invoice->update([
                'gstr1_period' => $validated['period'],
                'gstr1_status' => $validated['status'],
                'gstr1_reported_at' => now(),
            ]);

            $this->audit->activity(
                'invoice.gstr1_recorded',
                customer: $invoice->customer,
                metadata: ['invoice_no' => $invoice->invoice_no, 'period' => $validated['period'], 'status' => $validated['status']],
                description: "GSTR-1 {$validated['status']} for invoice {$invoice->invoice_no} ({$validated['period']})",
                subject: $invoice,
            );
        });

        return back()->with('success', 'GSTR-1 entry recorded.');
    }

    public function pdf(Request $request, Invoice $invoice): Response
    {
        $invoice->load(['customer.user', 'items']);
        $gstBreakdown = $invoice->gst_breakdown;

        $pdf = Pdf::loadView('admin.invoices.pdf', compact('invoice', 'gstBreakdown'))
            ->setPaper('a4');

        $bytes = $pdf->output();
        $this->pdfLog->record($invoice, ['pdf_bytes' => $bytes], $request->user());

        return $pdf->download("invoice-{$invoice->invoice_no}.pdf");
    }
}
