<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\User;
use App\Services\OrderNumberService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Preview and restore of a previous invoice version.
 *
 * A version snapshot is the tracked state of an invoice AFTER a change, so
 * restoring one means applying that earlier state to the invoice as it is now.
 * Two groups exist:
 *
 *  - the document group (dates, buyer details, notes, paper trail), which is
 *    restorable even on a settled invoice because it moves no money;
 *  - the amount group (discount, place of supply and the line items), which
 *    is refused on a terminal (void / cancelled / refunded) invoice.
 *
 * Amount restores go through BillingService::updateWithItems(), the ordinary
 * settlement engine: it keeps the payment rows, reconciles paid_amount and
 * the allocation ledger against the new total, and records the change as a
 * restored version. Document restores lock the invoice, apply the document
 * fields and append the restored version themselves. Neither path ever
 * rewrites or deletes a payment row.
 *
 * Never restorable: invoice_no, customer_id, order_id, status, paid_amount,
 * paid_at, seller_gstin, seller_state_code and created_at.
 */
final class InvoiceRestoreService
{
    /**
     * Invoice fields the document group restores.
     *
     * @var array<int, string>
     */
    private const DOCUMENT_FIELDS = [
        'invoice_date',
        'due_date',
        'notes',
        'billing_name',
        'billing_email',
        'billing_address',
        'shipping_address',
        'customer_gstin',
        'payment_terms',
        'reference',
        'remarks',
    ];

    /**
     * Invoice fields the amount group restores on the header; the line items
     * are the rest of the group.
     *
     * @var array<int, string>
     */
    private const AMOUNT_FIELDS = [
        'discount',
        'place_of_supply_code',
    ];

    /**
     * Document fields stored as dates, normalized to Y-m-d for comparison.
     *
     * @var array<int, string>
     */
    private const DATE_FIELDS = [
        'invoice_date',
        'due_date',
    ];

    public function __construct(
        private readonly BillingService $billing,
        private readonly InvoiceVersionRecorder $recorder,
    ) {}

    /**
     * What restoring $version would change, and what stands in the way.
     *
     * @return array{
     *     document: array<string, array{before: mixed, after: mixed}>,
     *     amounts: array<string, array{before: mixed, after: mixed}>,
     *     items: array{current: array<int, array<string, mixed>>, target: array<int, array<string, mixed>>, changed: bool},
     *     blockers: array<string, string>,
     *     has_payments: bool,
     *     target_version: int,
     *     target_change_type: string,
     *     target_created_at: string|null
     * }
     *
     * @throws ModelNotFoundException when the version belongs to another invoice
     */
    public function preview(Invoice $invoice, InvoiceVersion $version): array
    {
        $this->ensureBelongsToInvoice($invoice, $version);

        $document = $this->documentDiff($invoice, $version);
        $amounts = $this->amountsDiff($invoice, $version);
        $currentItems = $this->currentItems($invoice);
        $targetItems = $this->snapshotItems($version);

        $blockers = [];

        if ($this->isLatestVersion($invoice, $version)) {
            $blockers['version'] = 'This is already the current version.';
        }

        if (! $invoice->isFinanciallyEditable()) {
            $blockers['amounts'] = 'Amounts cannot be restored on a void, cancelled or refunded invoice.';
        }

        if (array_key_exists('invoice_date', $document)) {
            $targetDate = $this->targetInvoiceDate($version);

            if ($targetDate === null) {
                $blockers['invoice_date'] = 'The invoice date cannot be cleared.';
            } elseif ($this->isOutsideFinancialYear($invoice, $targetDate)) {
                $blockers['invoice_date'] = 'The invoice date cannot move outside the financial year of the invoice number.';
            }
        }

        return [
            'document' => $document,
            'amounts' => $amounts,
            'items' => [
                'current' => $currentItems,
                'target' => $targetItems,
                'changed' => $this->itemsChanged($currentItems, $targetItems),
            ],
            'blockers' => $blockers,
            'has_payments' => $invoice->hasPayments(),
            'target_version' => (int) $version->version,
            'target_change_type' => (string) $version->change_type,
            'target_created_at' => $version->created_at?->toDateTimeString(),
        ];
    }

    /**
     * Apply a previous version to the invoice.
     *
     * The document group is always restored. The amount group is restored
     * through the settlement engine only when $restoreAmounts is true and the
     * invoice is not terminal.
     *
     * @throws ModelNotFoundException when the version belongs to another invoice
     * @throws ValidationException when a requested group is blocked, the reason is blank,
     *                             or the target invoice date leaves the financial year
     */
    public function restore(Invoice $invoice, InvoiceVersion $version, bool $restoreAmounts, string $reason, ?User $actor = null): Invoice
    {
        $this->ensureBelongsToInvoice($invoice, $version);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required to restore a version.',
            ]);
        }

        if ($this->isLatestVersion($invoice, $version)) {
            throw ValidationException::withMessages([
                'restore' => 'This is already the current version.',
            ]);
        }

        if ($restoreAmounts && ! $invoice->isFinanciallyEditable()) {
            throw ValidationException::withMessages([
                'restore' => 'Amounts cannot be restored on a void, cancelled or refunded invoice.',
            ]);
        }

        $document = $this->documentDiff($invoice, $version);

        if (array_key_exists('invoice_date', $document)) {
            $targetDate = $this->targetInvoiceDate($version);

            if ($targetDate === null) {
                throw ValidationException::withMessages([
                    'invoice_date' => 'The invoice date cannot be cleared.',
                ]);
            }

            if ($this->isOutsideFinancialYear($invoice, $targetDate)) {
                throw ValidationException::withMessages([
                    'invoice_date' => 'The invoice date cannot move outside the financial year of the invoice number.',
                ]);
            }
        }

        if (! $restoreAmounts) {
            $this->restoreDocument($invoice, $version, $document, $reason, $actor);

            return $invoice->fresh();
        }

        $snapshot = (array) ($version->snapshot['invoice'] ?? []);
        $items = $this->restoreItemsPayload($invoice, $version);

        /** @var array<string, mixed> $invoiceData */
        $invoiceData = array_map(static fn (array $change): mixed => $change['after'], $document);

        // The engine derives the total from the amount and the lines, so the
        // amount follows the rebuilt lines exactly.
        $invoiceData['amount'] = round(array_sum(array_column($items, 'total')), 2);
        $invoiceData['discount'] = (float) ($snapshot['discount'] ?? 0);
        $invoiceData['place_of_supply_code'] = $snapshot['place_of_supply_code'] ?? $invoice->place_of_supply_code;

        $placeOfSupply = $invoiceData['place_of_supply_code'];

        $restored = $this->billing->updateWithItems(
            $invoice,
            $invoiceData,
            $items,
            $placeOfSupply !== null ? (string) $placeOfSupply : null,
            $reason,
            InvoiceVersionRecorder::TYPE_RESTORED,
            (int) $version->id,
        );

        return $restored->fresh() ?? $restored;
    }

    /**
     * Apply the document fields and append the restored version, atomically.
     *
     * @param  array<string, array{before: mixed, after: mixed}>  $document
     */
    private function restoreDocument(Invoice $invoice, InvoiceVersion $version, array $document, string $reason, ?User $actor): void
    {
        /** @var array<string, mixed> $payload */
        $payload = array_map(static fn (array $change): mixed => $change['after'], $document);

        DB::transaction(function () use ($invoice, $version, $payload, $reason, $actor): void {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $before = $this->recorder->snapshot($locked);

            if ($payload !== []) {
                $locked->update($payload);
            }

            $this->recorder->record(
                $locked->fresh(),
                InvoiceVersionRecorder::TYPE_RESTORED,
                $before,
                $reason,
                $actor?->id,
                [],
                (int) $version->id,
            );
        });
    }

    /**
     * The version must belong to the invoice it is restored onto.
     *
     * @throws ModelNotFoundException
     */
    private function ensureBelongsToInvoice(Invoice $invoice, InvoiceVersion $version): void
    {
        if ((int) $version->invoice_id !== (int) $invoice->id) {
            throw (new ModelNotFoundException)->setModel(InvoiceVersion::class, [(int) $version->id]);
        }
    }

    /**
     * The newest version is the invoice's current state; restoring it would
     * only append a no-op.
     */
    private function isLatestVersion(Invoice $invoice, InvoiceVersion $version): bool
    {
        $latest = (int) InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->max('version');

        return $latest === (int) $version->version;
    }

    /**
     * The document fields whose target value differs from the invoice now,
     * with the current value as `before` and the target as `after`.
     *
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function documentDiff(Invoice $invoice, InvoiceVersion $version): array
    {
        $snapshot = (array) ($version->snapshot['invoice'] ?? []);

        $diff = [];

        foreach (self::DOCUMENT_FIELDS as $field) {
            $before = $this->currentValue($invoice, $field);
            $after = $this->snapshotValue($field, $snapshot[$field] ?? null);

            if (! $this->valuesEqual($before, $after)) {
                $diff[$field] = ['before' => $before, 'after' => $after];
            }
        }

        return $diff;
    }

    /**
     * The header amount fields whose target value differs from the invoice now.
     *
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function amountsDiff(Invoice $invoice, InvoiceVersion $version): array
    {
        $snapshot = (array) ($version->snapshot['invoice'] ?? []);

        $diff = [];

        foreach (self::AMOUNT_FIELDS as $field) {
            $before = $this->currentValue($invoice, $field);
            $after = $this->snapshotValue($field, $snapshot[$field] ?? null);

            if (! $this->valuesEqual($before, $after)) {
                $diff[$field] = ['before' => $before, 'after' => $after];
            }
        }

        return $diff;
    }

    /**
     * The invoice's current value for a restorable field, normalized the same
     * way as the snapshot value so the two compare cleanly.
     */
    private function currentValue(Invoice $invoice, string $field): mixed
    {
        if (in_array($field, self::DATE_FIELDS, true)) {
            return $invoice->{$field}?->toDateString();
        }

        if ($field === 'discount') {
            return (float) $invoice->discount;
        }

        return $invoice->getAttribute($field);
    }

    /**
     * A snapshot value for a restorable field, normalized for comparison.
     */
    private function snapshotValue(string $field, mixed $value): mixed
    {
        if (in_array($field, self::DATE_FIELDS, true)) {
            return $this->dateValue($value);
        }

        if ($field === 'discount') {
            return (float) ($value ?? 0);
        }

        return $value;
    }

    /**
     * Two values are equal when both are null or empty strings, when both are
     * numeric and within tolerance (the DB hands decimals back as strings), or
     * when their string forms match.
     */
    private function valuesEqual(mixed $before, mixed $after): bool
    {
        $before = $before === '' ? null : $before;
        $after = $after === '' ? null : $after;

        if ($before === null || $after === null) {
            return $before === $after;
        }

        if (is_numeric($before) && is_numeric($after)) {
            return abs((float) $before - (float) $after) < 0.000001;
        }

        return (string) $before === (string) $after;
    }

    /**
     * A date value as Y-m-d, or null when absent.
     */
    private function dateValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->toDateString();
    }

    /**
     * The target snapshot's invoice date, normalized, or null when it has none.
     */
    private function targetInvoiceDate(InvoiceVersion $version): ?string
    {
        return $this->dateValue($version->snapshot['invoice']['invoice_date'] ?? null);
    }

    /**
     * Whether the target date falls outside the financial year of the
     * invoice number (anchored on the invoice's own date, else its creation).
     */
    private function isOutsideFinancialYear(Invoice $invoice, string $targetDate): bool
    {
        $anchor = $invoice->invoice_date ?? $invoice->created_at;

        if ($anchor === null) {
            return false;
        }

        return OrderNumberService::financialYearLabel(CarbonImmutable::parse($targetDate))
            !== OrderNumberService::financialYearLabel($anchor);
    }

    /**
     * The invoice's current lines, in display order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function currentItems(Invoice $invoice): array
    {
        return $invoice->items()
            ->orderBy('id')
            ->get()
            ->map(static fn ($item): array => [
                'id' => (int) $item->id,
                'description' => (string) $item->description,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'hsn_sac_code' => $item->hsn_sac_code,
                'total' => (float) $item->total,
            ])
            ->all();
    }

    /**
     * The target version's lines, keyed by their snapshot id.
     *
     * @return array<int, array<string, mixed>>
     */
    private function snapshotItems(InvoiceVersion $version): array
    {
        $items = [];

        foreach ((array) ($version->snapshot['items'] ?? []) as $id => $item) {
            $items[] = [
                'id' => (int) $id,
                'description' => (string) ($item['description'] ?? ''),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'unit_price' => (float) ($item['unit_price'] ?? 0),
                'hsn_sac_code' => $item['hsn_sac_code'] ?? null,
                'total' => (float) ($item['total'] ?? 0),
            ];
        }

        return $items;
    }

    /**
     * Whether the line sets differ in content. Line ids are not compared: an
     * edit recreates every line, so the ids never survive a version.
     *
     * @param  array<int, array<string, mixed>>  $current
     * @param  array<int, array<string, mixed>>  $target
     */
    private function itemsChanged(array $current, array $target): bool
    {
        if (count($current) !== count($target)) {
            return true;
        }

        foreach ($current as $index => $line) {
            $other = $target[$index];

            if ((string) ($line['description'] ?? '') !== (string) ($other['description'] ?? '')
                || (string) ($line['hsn_sac_code'] ?? '') !== (string) ($other['hsn_sac_code'] ?? '')
                || ! $this->valuesEqual($line['quantity'], $other['quantity'])
                || ! $this->valuesEqual($line['unit_price'], $other['unit_price'])
                || ! $this->valuesEqual($line['total'], $other['total'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line payload for an amount restore: each snapshot line with its
     * billed total recomputed from quantity and unit price, carrying its id
     * only when that id still exists on the invoice (so the settlement engine
     * can carry forward the per-line detail the payload does not hold).
     *
     * @return array<int, array<string, mixed>>
     */
    private function restoreItemsPayload(Invoice $invoice, InvoiceVersion $version): array
    {
        $existingIds = $invoice->items()
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $items = [];

        foreach ((array) ($version->snapshot['items'] ?? []) as $id => $item) {
            $quantity = (int) ($item['quantity'] ?? 1);
            $unitPrice = (float) ($item['unit_price'] ?? 0);

            $line = [
                'description' => (string) ($item['description'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'hsn_sac_code' => $item['hsn_sac_code'] ?? null,
                'total' => round($quantity * $unitPrice, 2),
            ];

            if (in_array((int) $id, $existingIds, true)) {
                $line['id'] = (int) $id;
            }

            // An explicit override from the snapshot wins, including null
            // (an explicit clear); an absent key lets carry-forward inherit.
            if (array_key_exists('tax_rate_override', $item)) {
                $line['tax_rate_override'] = $item['tax_rate_override'];
            }

            $items[] = $line;
        }

        return $items;
    }
}
