<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\InvoiceVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Append-only financial history for invoices.
 *
 * Every money-moving mutation records one immutable version: the tracked
 * invoice and line state before and after, the dot-path field diff, the actor,
 * the reason and the tax / payment / accounting impacts. Unlike ActivityLog,
 * which is retention-pruned, these rows are the legal record and are never
 * updated or deleted.
 *
 * The recorder is deliberately independent of BillingService's money math: it
 * observes and stores, it never changes totals, GST or payment behaviour.
 */
class InvoiceVersionRecorder
{
    public const TYPE_CREATED = 'created';

    public const TYPE_EDITED = 'edited';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const TYPE_PAYMENT_RECORDED = 'payment_recorded';

    public const TYPE_REFUNDED = 'refunded';

    public const TYPE_RESTORED = 'restored';

    public const TYPE_BASELINE = 'baseline';

    /**
     * Invoice columns a version tracks. Everything else (ids, timestamps,
     * relations) is deliberately excluded so the snapshot stays stable.
     *
     * @var array<int, string>
     */
    private const TRACKED_INVOICE_FIELDS = [
        'invoice_no',
        'invoice_date',
        'customer_id',
        'order_id',
        'status',
        'amount',
        'tax',
        'tax_rate',
        'discount',
        'round_off',
        'total',
        'paid_amount',
        'paid_at',
        'due_date',
        'gst_enabled',
        'cgst_rate',
        'cgst_amount',
        'sgst_rate',
        'sgst_amount',
        'igst_rate',
        'igst_amount',
        'place_of_supply_code',
        'billing_name',
        'billing_email',
        'billing_address',
        'shipping_address',
        'customer_gstin',
        'seller_gstin',
        'seller_state_code',
        'payment_terms',
        'reference',
        'remarks',
        'notes',
    ];

    /**
     * Invoice-line columns a version tracks.
     *
     * @var array<int, string>
     */
    private const TRACKED_ITEM_FIELDS = [
        'product_id',
        'order_item_id',
        'description',
        'hsn_sac_code',
        'quantity',
        'unit_price',
        'total',
        'gst_enabled',
        'gst_rate',
        'tax_rate_override',
        'gst_type',
        'cgst_rate',
        'cgst_amount',
        'sgst_rate',
        'sgst_amount',
        'igst_rate',
        'igst_amount',
        'billed_due_date',
        'billed_cycle_months',
        'config_options',
    ];

    /**
     * The tracked state of an invoice and its lines, as raw stored values.
     *
     * Raw attributes are read on purpose: the snapshot must be exactly what
     * the database holds, independent of casts or loaded relations. The row is
     * re-read first because the caller's instance may predate DB-defaulted
     * columns (for example the model createWithItems() returned), which would
     * otherwise diff as phantom null -> default changes. The items are always
     * queried fresh (never a cached relation) and keyed by id, and every array
     * is sorted so equal state serializes identically.
     *
     * @return array{invoice: array<string,mixed>, items: array<int|string, array<string,mixed>>}
     */
    public function snapshot(Invoice $invoice): array
    {
        $invoice = $invoice->fresh() ?? $invoice;

        $invoiceAttributes = $this->trackedAttributes($invoice, self::TRACKED_INVOICE_FIELDS);

        $items = [];

        foreach ($invoice->items()->get() as $item) {
            $items[$item->getKey()] = $this->trackedAttributes($item, self::TRACKED_ITEM_FIELDS);
        }

        ksort($items);

        return [
            'invoice' => $invoiceAttributes,
            'items' => $items,
        ];
    }

    /**
     * Append one immutable version for a change that already happened.
     *
     * The invoice row is locked for the duration so two concurrent settlements
     * cannot claim the same version number; the unique (invoice_id, version)
     * index is the backstop. On the first recorded change of an invoice that
     * predates this history, a baseline version of the pre-change state is
     * inserted first, so the diff of the first change is never against nothing.
     *
     * Impacts default to the delta between the before and after snapshots (tax
     * and paid_amount) and can be overridden by the caller when the accounting
     * meaning differs from the raw column delta.
     *
     * @param  array{invoice: array, items: array}  $before
     * @param  array{tax_impact?:float,payment_impact?:float,accounting_impact?:float}  $impacts
     */
    public function record(
        Invoice $invoice,
        string $changeType,
        array $before,
        ?string $reason = null,
        ?int $actorId = null,
        array $impacts = [],
        ?int $restoredFromVersionId = null,
    ): InvoiceVersion {
        return DB::transaction(function () use ($invoice, $changeType, $before, $reason, $actorId, $impacts, $restoredFromVersionId): InvoiceVersion {
            Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $actorId ??= auth()->id();

            $lastVersion = (int) (InvoiceVersion::where('invoice_id', $invoice->id)->max('version') ?? 0);

            if ($lastVersion === 0 && $changeType !== self::TYPE_CREATED && $before !== []) {
                InvoiceVersion::create([
                    'invoice_id' => $invoice->id,
                    'version' => 1,
                    'change_type' => self::TYPE_BASELINE,
                    'reason' => 'Baseline captured before the first recorded change',
                    'actor_id' => $actorId,
                    'snapshot' => $before,
                    'changed_fields' => null,
                    'tax_impact' => 0,
                    'payment_impact' => 0,
                    'accounting_impact' => 0,
                    'restored_from_version_id' => null,
                    'created_at' => now(),
                ]);

                $lastVersion = 1;
            }

            $after = $this->snapshot($invoice->fresh());

            $taxImpact = array_key_exists('tax_impact', $impacts)
                ? (float) $impacts['tax_impact']
                : (float) ($after['invoice']['tax'] ?? 0) - (float) ($before['invoice']['tax'] ?? 0);

            $paymentImpact = array_key_exists('payment_impact', $impacts)
                ? (float) $impacts['payment_impact']
                : (float) ($after['invoice']['paid_amount'] ?? 0) - (float) ($before['invoice']['paid_amount'] ?? 0);

            $accountingImpact = array_key_exists('accounting_impact', $impacts)
                ? (float) $impacts['accounting_impact']
                : $paymentImpact;

            return InvoiceVersion::create([
                'invoice_id' => $invoice->id,
                'version' => $lastVersion + 1,
                'change_type' => $changeType,
                'reason' => $reason ?? $this->defaultReason($changeType),
                'actor_id' => $actorId,
                'snapshot' => $after,
                'changed_fields' => $this->diff($before, $after),
                'tax_impact' => round($taxImpact, 2),
                'payment_impact' => round($paymentImpact, 2),
                'accounting_impact' => round($accountingImpact, 2),
                'restored_from_version_id' => $restoredFromVersionId,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * The changed leaf paths between two snapshots, with their before/after
     * values: `invoice.total`, `items.12.unit_price`, …
     *
     * Two numeric values are equal when their float value is equal (the DB
     * hands back decimals as strings, callers pass ints and floats); anything
     * else compares strictly. A path present on one side only is a change with
     * null on the missing side.
     *
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $flatBefore = $this->flatten($before);
        $flatAfter = $this->flatten($after);

        $changed = [];

        $paths = array_unique(array_merge(array_keys($flatBefore), array_keys($flatAfter)));

        foreach ($paths as $path) {
            $hasBefore = array_key_exists($path, $flatBefore);
            $hasAfter = array_key_exists($path, $flatAfter);

            $beforeValue = $hasBefore ? $flatBefore[$path] : null;
            $afterValue = $hasAfter ? $flatAfter[$path] : null;

            // A path present on one side only is always a change, even when
            // the present side holds null: the field itself appeared or
            // disappeared.
            if ($hasBefore === $hasAfter && $this->valuesEqual($beforeValue, $afterValue)) {
                continue;
            }

            $changed[$path] = ['before' => $beforeValue, 'after' => $afterValue];
        }

        return $changed;
    }

    /**
     * Flatten a nested snapshot to dot-path => scalar leaves.
     *
     * @return array<string, mixed>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $flat += $this->flatten($value, $path);

                continue;
            }

            $flat[$path] = $value;
        }

        return $flat;
    }

    private function valuesEqual(mixed $before, mixed $after): bool
    {
        if (is_numeric($before) && is_numeric($after)) {
            return (float) $before === (float) $after;
        }

        return $before === $after;
    }

    /**
     * Only the tracked fields actually present on the model, sorted.
     *
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    private function trackedAttributes(Model $model, array $fields): array
    {
        $raw = $model->getAttributes();
        $tracked = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $raw)) {
                $tracked[$field] = $raw[$field];
            }
        }

        ksort($tracked);

        return $tracked;
    }

    private function defaultReason(string $changeType): ?string
    {
        return match ($changeType) {
            self::TYPE_CREATED => 'Invoice created',
            self::TYPE_PAYMENT_RECORDED => 'Payment recorded',
            self::TYPE_REFUNDED => 'Invoice refunded',
            self::TYPE_STATUS_CHANGED => 'Invoice status changed',
            default => null,
        };
    }
}
