<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Services\Billing\FinancialPeriodService;
use App\Services\OrderNumberService;
use App\Support\GstStateCodes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * The invoice form's contract.
 *
 * Store and update live in one request so their rules cannot drift apart —
 * they had, and the drift is how a create form could post an "amount" the
 * server ignored, while an edit form posted a customer the server refused.
 *
 * Three rules are worth naming:
 *
 *  - the amount is derived from the line items, never posted;
 *  - a status that means "the money moved" (paid, partial, refunded) is not
 *    settable here — those belong to the payment and refund actions;
 *  - a form opened before the invoice changed is stale, and says so instead
 *    of failing every line id it posts.
 */
class InvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The policy is the authority; the route middleware is the coarse gate.
        return true;
    }

    public function rules(): array
    {
        $invoice = $this->route('invoice');

        if ($invoice instanceof Invoice) {
            return $this->updateRules($invoice);
        }

        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'round_off' => ['nullable', 'numeric'],
            'status' => ['required', 'in:draft,sent'],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'payment_terms' => ['nullable', 'string', 'max:50'],
            'reference' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'place_of_supply_code' => ['nullable', Rule::in(GstStateCodes::codes())],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:20'],
            'items.*.tax_rate_override' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function updateRules(Invoice $invoice): array
    {
        // A posted line set, discount or round-off can move the invoice's total.
        $hasFinancialInput = $this->has('items') || $this->has('discount') || $this->has('round_off');

        // Terminal invoices, GST-reported ones, and edits that touch no
        // money, keep the document-only rules: amounts stay frozen and only
        // the paper trail (status, dates, buyer details, notes) remains
        // editable.
        if ($invoice->isGstLocked() || ! $invoice->requiresSettlementPath($hasFinancialInput)) {
            $rules = [
                'status' => ['sometimes', 'string', Rule::in(array_keys($invoice->editableStatusTransitions()))],
                // Document fields stay editable once money moved: they
                // describe the buyer and the paper trail, not the amount.
                // place_of_supply_code is deliberately absent here — it is
                // tax-relevant and must not move on a settled invoice.
                'invoice_date' => ['nullable', 'date'],
                'billing_name' => ['nullable', 'string', 'max:255'],
                'billing_email' => ['nullable', 'email', 'max:255'],
                'billing_address' => ['nullable', 'string', 'max:2000'],
                'shipping_address' => ['nullable', 'string', 'max:2000'],
                'customer_gstin' => ['nullable', 'string', 'max:20'],
                'payment_terms' => ['nullable', 'string', 'max:50'],
                'reference' => ['nullable', 'string', 'max:255'],
                'remarks' => ['nullable', 'string', 'max:2000'],
                'due_date' => ['nullable', 'date'],
                'notes' => ['nullable', 'string', 'max:1000'],
                'edit_reason' => ['nullable', 'string', 'max:1000'],
                'updated_at' => ['nullable', 'date'],
            ];

            // An IRN or a GSTR-1 entry freezes the identity and tax fields
            // that feed it (see Invoice::gstLockedFields): correcting them
            // would leave the IRP and the filed return stating something the
            // document no longer says. The paper trail stays editable.
            if ($invoice->isGstLocked()) {
                foreach (['invoice_date', 'billing_name', 'billing_email', 'billing_address', 'shipping_address', 'customer_gstin'] as $field) {
                    unset($rules[$field]);
                }
            }

            return $rules;
        }

        $rules = [
            // The customer is NOT reassignable here: an invoice belongs to
            // the customer it was raised for. A posted customer_id is ignored.
            'discount' => ['sometimes', 'numeric', 'min:0'],
            'round_off' => ['sometimes', 'numeric'],
            'status' => ['required', 'string', Rule::in(array_keys($invoice->editableStatusTransitions()))],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'billing_name' => ['nullable', 'string', 'max:255'],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'billing_address' => ['nullable', 'string', 'max:2000'],
            'shipping_address' => ['nullable', 'string', 'max:2000'],
            'customer_gstin' => ['nullable', 'string', 'max:20'],
            'payment_terms' => ['nullable', 'string', 'max:50'],
            'reference' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'place_of_supply_code' => ['nullable', Rule::in(GstStateCodes::codes())],
            'notes' => ['nullable', 'string', 'max:1000'],
            'edit_reason' => ['nullable', 'string', 'max:1000'],
            'updated_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            // Existing lines identify themselves so the save can restore what
            // the form cannot post back: the product link (which also drives
            // per-product GST) and the options the line bills for. Absent on a
            // line the admin just added. Scoped to THIS invoice — the id comes
            // from the browser, and one belonging to another invoice must not
            // be able to pull that invoice's product and configuration here.
            'items.*.id' => [
                'nullable',
                'integer',
                // One stored line cannot be two submitted lines. Without this,
                // a duplicated row would hand its product — and therefore its
                // per-product GST treatment — to a line that is not it.
                'distinct',
                Rule::exists('invoice_items', 'id')->where('invoice_id', $invoice->id),
            ],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.hsn_sac_code' => ['nullable', 'string', 'max:20'],
            'items.*.tax_rate_override' => ['nullable', 'numeric', 'between:0,100'],
        ];

        // With payments recorded the settlement plan decides the status, and
        // the lines may be left alone (a discount-only edit). Every line rule
        // still applies to whatever lines are posted.
        if ($invoice->hasPayments()) {
            $rules['status'] = ['sometimes', 'string', Rule::in(array_keys($invoice->editableStatusTransitions()))];
            $rules['items'] = ['sometimes', 'array', 'min:1'];
        }

        return $rules;
    }

    /**
     * A form opened before the invoice changed is stale.
     *
     * The line ids it posts are gone by then, so every one of them would
     * fail validation with a message about ids the admin never saw. Say what
     * actually happened instead, and stop before anything is written.
     */
    protected function prepareForValidation(): void
    {
        $posted = $this->input('updated_at');
        $invoice = $this->route('invoice');

        if ($posted === null || $posted === '' || ! $invoice instanceof Invoice) {
            return;
        }

        // Carbon::parse() throws on garbage, and this runs before the rules
        // can report it: validate the timestamp first so a malformed value is
        // a field error, not a 500.
        if (validator(['updated_at' => $posted], ['updated_at' => ['date']])->fails()) {
            throw ValidationException::withMessages([
                'updated_at' => 'The last-updated timestamp is invalid. Reload the page and try again.',
            ]);
        }

        $current = $invoice->updated_at?->toDateTimeString();

        if ($current === null || Carbon::parse($posted)->toDateTimeString() === $current) {
            return;
        }

        throw ValidationException::withMessages([
            'updated_at' => 'This invoice was changed by someone else while you had it open. Reload the page and try again.',
        ]);
    }

    /**
     * The amount is derived from the lines, so the discount ceiling can only
     * be checked once the lines are known.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->guardInvoiceDateFinancialYear($validator);
            $this->guardFinancialPeriod($validator);

            $invoice = $this->route('invoice');
            $hasFinancialInput = $this->has('items') || $this->has('discount') || $this->has('round_off');

            if ($invoice instanceof Invoice) {
                // Void, cancelled and refunded are terminal: their amounts are
                // history. Reissue or adjust instead of rewriting them.
                if (! $invoice->isFinanciallyEditable() && $hasFinancialInput) {
                    $validator->errors()->add(
                        'items',
                        'This invoice is void, cancelled or refunded, so its amounts cannot change. Reissue it or raise an adjustment instead.'
                    );
                }

                // A financial change to an invoice with payments moves the
                // settlement against real money, so it must say why.
                if ($invoice->hasPayments() && $hasFinancialInput && blank($this->input('edit_reason'))) {
                    $validator->errors()->add(
                        'edit_reason',
                        'A reason is required when changing an invoice with payments.'
                    );
                }

                // Once an IRN exists or GSTR-1 carries the invoice, its
                // identity and tax fields are frozen: the reported record and
                // the document must keep saying the same thing. Presence, not
                // value, is what counts — a cleared field would rewrite the
                // document just the same.
                if ($invoice->isGstLocked()) {
                    $lockedInput = array_filter(
                        [...$invoice->gstLockedFields(), 'items', 'discount', 'place_of_supply_code'],
                        fn (string $field): bool => array_key_exists($field, $this->all())
                    );

                    if ($lockedInput !== []) {
                        $validator->errors()->add(
                            'gst',
                            'This invoice has an IRN or is reported in GSTR-1, so its identity and tax fields cannot be edited directly. Cancel the IRN within its window, amend the return, or void and reissue the invoice.'
                        );
                    }
                }
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Without posted lines the stored amount is the ceiling: a
            // discount-only edit still changes the total against it.
            if ($this->has('items')) {
                $amount = 0.0;

                foreach ((array) $this->input('items', []) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $amount += (float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0);
                }

                $amount = round($amount, 2);
            } elseif ($invoice instanceof Invoice) {
                $amount = (float) $invoice->amount;
            } else {
                return;
            }

            $discount = (float) $this->input('discount', 0);

            if ($discount > $amount) {
                $validator->errors()->add(
                    'discount',
                    'The discount cannot be larger than the invoice amount ('.number_format($amount, 2).').'
                );
            }
        });
    }

    /**
     * The invoice number is issued for a financial year, so the document
     * date may not move out of it: the number would then claim a year the
     * document does not. Cancelling and reissuing is the honest path.
     */
    private function guardInvoiceDateFinancialYear(Validator $validator): void
    {
        // The date rule already rejected it; parsing it here would throw.
        if ($validator->errors()->has('invoice_date')) {
            return;
        }

        $invoice = $this->route('invoice');
        $invoiceDate = $this->input('invoice_date');

        if (! $invoice instanceof Invoice || ! is_string($invoiceDate) || $invoiceDate === '') {
            return;
        }

        $anchor = $invoice->invoice_date ?? $invoice->created_at;

        if ($anchor === null) {
            return;
        }

        if (OrderNumberService::financialYearLabel(Carbon::parse($invoiceDate)) === OrderNumberService::financialYearLabel($anchor)) {
            return;
        }

        $validator->errors()->add(
            'invoice_date',
            'The invoice date cannot move outside the financial year of the invoice number. Cancel and reissue the invoice instead.'
        );
    }

    /**
     * A locked or closed financial period freezes the financial fields of the
     * invoices inside it. The document date decides the period, so both the
     * period the invoice is in now and the one a posted date would move it to
     * are checked; only accounting.reopen_period may pass.
     *
     * The paper trail (notes, remarks, buyer details) stays editable: the
     * guard only fires when the request changes something financial.
     */
    private function guardFinancialPeriod(Validator $validator): void
    {
        // The date rule already rejected it; parsing it here would throw.
        if ($validator->errors()->has('invoice_date')) {
            return;
        }

        $invoice = $this->route('invoice');
        $periods = app(FinancialPeriodService::class);

        $postedDate = $this->filled('invoice_date') ? (string) $this->input('invoice_date') : null;
        $targetPeriod = $postedDate !== null ? $periods->forDate($postedDate) : null;

        // Create: there is no current period yet, only the posted date's.
        if (! $invoice instanceof Invoice) {
            if ($targetPeriod !== null
                && ! $targetPeriod->isOpen()
                && ! $this->user()?->hasPermission('accounting.reopen_period')) {
                $validator->errors()->add('period', $periods->lockedMessage($targetPeriod));
            }

            return;
        }

        $currentDate = $invoice->invoice_date ?? $invoice->created_at;
        $currentPeriod = $currentDate !== null ? $periods->forDate($currentDate) : null;

        $changesFinancial = $this->has('items')
            || $this->has('discount')
            || $this->has('round_off')
            || $this->has('place_of_supply_code')
            || ($postedDate !== null && $postedDate !== $invoice->invoice_date?->toDateString());

        $blocked = ($currentPeriod !== null && ! $currentPeriod->isOpen())
            || ($targetPeriod !== null && ! $targetPeriod->isOpen());

        if ($changesFinancial && $blocked && ! $this->user()?->hasPermission('accounting.reopen_period')) {
            $period = $currentPeriod !== null && ! $currentPeriod->isOpen() ? $currentPeriod : $targetPeriod;

            if ($period instanceof FinancialPeriod) {
                $validator->errors()->add('period', $periods->lockedMessage($period));
            }
        }
    }
}
