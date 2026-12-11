<?php

namespace App\Services;

use App\Events\OrderCreated;
use App\Events\OrderPaid;
use App\Jobs\RunOrderLifecycleVerb;
use App\Jobs\RunOrderProvisioning;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Services\Billing\InvoiceVersionRecorder;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Provisioning\ProvisioningDispatcher;
use App\Support\Logging\AppLog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Order lifecycle service (gap-fillup T1.2).
 *
 * Owns the guarded order state machine. Mirrors DomainService's transition
 * idiom: a TRANSITIONS map, idempotent same-state short-circuit, InvalidArgument
 * on illegal moves, and an immutable status-history audit row per hop.
 *
 * The map is ADDITIVE over the pre-existing controller transitions so the
 * legacy admin paths (pending→active direct activation, active→suspended)
 * keep working while the richer paid/provisioning/failed track is added.
 *
 * Activation side-effects live here too: a pending→active hop seeds the
 * recurring-billing schedule (next_billing_date) and fires OrderCreated (the
 * provisioning trigger stub), so every caller — admin UI, API, jobs — gets
 * the same lifecycle behavior.
 *
 * So do the ENDING side-effects. Suspension, reactivation and termination used
 * to change nothing but the status column, so a suspended order left a live
 * control-panel account serving the customer's site and a terminated one left
 * it running forever. Each of those hops now syncs the local hosting account
 * and calls the product's provisioning module (see applyLifecycleEffects).
 */
class OrderService
{
    public function __construct(
        private readonly HostingService $hosting,
        private readonly ProvisioningDispatcher $provisioning,
    ) {}

    /**
     * State machine: source status => allowed destination statuses.
     * Terminal states (cancelled / terminated) have no outgoing edges.
     */
    private const TRANSITIONS = [
        Order::STATUS_PENDING => [Order::STATUS_PAID, Order::STATUS_ACTIVE, Order::STATUS_CANCELLED],
        Order::STATUS_PAID => [Order::STATUS_PROVISIONING, Order::STATUS_ACTIVE, Order::STATUS_CANCELLED],
        Order::STATUS_PROVISIONING => [Order::STATUS_ACTIVE, Order::STATUS_FAILED, Order::STATUS_CANCELLED],
        Order::STATUS_FAILED => [Order::STATUS_ACTIVE, Order::STATUS_CANCELLED],
        Order::STATUS_ACTIVE => [Order::STATUS_SUSPENDED, Order::STATUS_CANCELLED, Order::STATUS_TERMINATED],
        Order::STATUS_SUSPENDED => [Order::STATUS_ACTIVE, Order::STATUS_CANCELLED, Order::STATUS_TERMINATED],
        Order::STATUS_CANCELLED => [],
        Order::STATUS_TERMINATED => [],
    ];

    /**
     * Provisioning slugs that auto-provision on invoice payment. Anything
     * else (the 'manual' slug) lands the order in 'provisioning' for admin
     * handling. Derived from IntegrationRegistry::slugs() plus 'custom'.
     */
    public const AUTO_PROVISION_MODULES = ['cpanel', 'plesk', 'directadmin', 'virtualizor', 'hyperv', 'proxmox', 'ssl', 'custom'];

    /**
     * @return list<string>
     */
    private static function autoProvisionSlugs(): array
    {
        try {
            $slugs = app(IntegrationRegistry::class)->slugs();
            $slugs[] = 'custom';

            return array_values(array_unique($slugs));
        } catch (\Throwable) {
            return self::AUTO_PROVISION_MODULES;
        }
    }

    /**
     * Apply a guarded status transition and persist an audit row.
     *
     * @throws InvalidArgumentException when the transition is not allowed
     */
    public function transition(Order $order, string $to, ?string $notes = null): Order
    {
        $to = strtolower(trim($to));

        if (! in_array($to, Order::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown order status: {$to}");
        }

        if ($order->status === $to) {
            return $order; // idempotent — no audit row
        }

        if (! $this->canTransition($order, $to)) {
            throw new InvalidArgumentException(
                "Order cannot move from '{$order->status}' to '{$to}'."
            );
        }

        $from = $order->status;

        DB::transaction(function () use ($order, $from, $to, $notes) {
            $order->status = $to;

            if (in_array($from, [Order::STATUS_PENDING, Order::STATUS_PAID, Order::STATUS_PROVISIONING, Order::STATUS_FAILED], true) && $to === Order::STATUS_ACTIVE) {
                // Per-service recurring schedule (WHMCS model): each order item
                // (the purchased product/service) renews on ITS OWN billing
                // cycle, so activation seeds every recurring item's next
                // billing date. The order's next_billing_date is kept purely as
                // a summary — the earliest item date — for the orders list.
                // `failed -> active` is the manual retry path: the first
                // activation attempt rolled back, so re-seeding is required
                // here just as much as on a fresh activation.
                $nextDates = [];
                foreach ($order->items as $item) {
                    $cycle = $item->billing_cycle ?? $order->billing_cycle;
                    $next = $this->nextBillingDate($cycle, $order);

                    if ($next !== null) {
                        $item->update([
                            'next_billing_date' => $next,
                            'next_invoice_date' => $next,
                            'billing_cycles_count' => $item->billing_cycles_count ?? 1,
                        ]);
                        $nextDates[] = $next;
                    }
                }

                if ($order->items->isEmpty()) {
                    // Legacy order-level activation (orders created before the
                    // per-item billing columns): keep the order's own schedule.
                    $order->next_billing_date = $this->nextBillingDate($order->billing_cycle, $order);
                    $order->next_invoice_date = $order->next_billing_date;
                } else {
                    $order->next_billing_date = $nextDates !== [] ? min($nextDates) : null;
                    $order->next_invoice_date = $order->next_billing_date;
                }

                // Provision: create the hosting account (when the product
                // is a hosting service) and lease the IPs the product's flags
                // declare when available. IP leasing is best-effort — an
                // exhausted IPAM pool never blocks activation; IPs are
                // assigned later from the hosting page. On a failed->active
                // retry the earlier attempt rolled back, so re-provisioning
                // is exactly what the retry must do.
                $this->hosting->provisionFromOrder($order);
            }

            // Local records for the ending hops (suspend / reactivate /
            // terminate). Kept inside the transaction because it is pure
            // database work; the remote panel call is made after the commit.
            $this->syncHostingAccount($order, $from, $to, $notes);
            $this->voidOpenInvoices($order, $to);

            $order->save();

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => $from,
                'to_status' => $to,
                'changed_by_user_id' => auth()->id(),
                'notes' => $notes,
            ]);
        });

        $order = $order->refresh();

        // Tell the panel. Post-commit and best-effort, for the same reason
        // provisioning runs outside the activation transaction: an HTTP call to
        // a panel must not hold database locks, and an unreachable panel must
        // not veto the operator's decision to suspend or terminate. Failures
        // are logged and written to provisioning_events for the operator.
        $this->maybeAutoProvisionOnActivation($order, $from, $to);
        $this->applyLifecycleEffects($order, $from, $to, $notes);

        if ($from === Order::STATUS_PENDING && $to === Order::STATUS_ACTIVE) {
            OrderCreated::dispatch($order);
        }

        if ($to === Order::STATUS_PAID) {
            OrderPaid::dispatch($order);
        }

        return $order;
    }

    /**
     * Statuses that end an order's service for good. `cancelled` is included
     * deliberately: the state machine allows active/suspended → cancelled, and
     * an order cancelled after it was provisioned must release the account just
     * as a termination does — otherwise "cancelled" silently means "still
     * running, still costing you a licence".
     */
    private const ENDING_STATUSES = [Order::STATUS_CANCELLED, Order::STATUS_TERMINATED];

    /**
     * Statuses from which an order has (or may have) a live service worth
     * ending. A pending order cancelled before payment never had one.
     */
    private const PROVISIONED_STATUSES = [
        Order::STATUS_ACTIVE,
        Order::STATUS_SUSPENDED,
        Order::STATUS_PROVISIONING,
        Order::STATUS_FAILED,
    ];

    /**
     * Keep the local hosting_accounts row in step with the order's status.
     *
     * Guarded by HostingService's own state rules, which throw when the account
     * is not in a status the verb allows (e.g. suspending an already-suspended
     * account). Those are not errors here — the end state is what was wanted —
     * so they are swallowed rather than rolling back the order transition.
     */
    private function syncHostingAccount(Order $order, string $from, string $to, ?string $notes): void
    {
        // Queried rather than read off the relation: callers hand us orders
        // with all sorts of eager-loading histories, and acting on a stale
        // cached account (or a cached null) would silently skip the sync.
        $account = $order->hostingAccount()->first();

        if ($account === null) {
            return;
        }

        try {
            if ($to === Order::STATUS_SUSPENDED) {
                $this->hosting->suspend($account, $notes);

                return;
            }

            if ($from === Order::STATUS_SUSPENDED && $to === Order::STATUS_ACTIVE) {
                $this->hosting->unsuspend($account);

                return;
            }

            if (in_array($to, self::ENDING_STATUSES, true)) {
                $this->hosting->terminate($account, $notes);
            }
        } catch (\Throwable $e) {
            AppLog::provisioning()->warning('Hosting account could not follow the order status', [
                'order_id' => $order->id,
                'account_id' => $account->id,
                'from' => $from,
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Invoice statuses that are still collectable — the ones an ending order
     * must stop being able to collect on.
     */
    private const COLLECTABLE_INVOICE_STATUSES = [
        Invoice::STATUS_DRAFT,
        Invoice::STATUS_SENT,
        Invoice::STATUS_OVERDUE,
    ];

    /**
     * Void the order's outstanding invoices when the order ends.
     *
     * Cancelling an order used to leave its invoice open and payable. The
     * customer could still pay it — and because AdvanceOrderOnPayment only acts
     * on a `pending` order, the money arrived against a cancelled order and
     * nothing happened and nobody was told. Since payments can now also settle
     * asynchronously by webhook, without anyone watching, that had to close.
     *
     * Only invoices with NO money against them are voided. A paid or partly
     * paid invoice is left exactly as it is: voiding it would misstate revenue
     * that genuinely moved, and the refund is a decision for a human, not a
     * side effect of a status change. Same rule as Invoice::isAmountLocked().
     *
     * Written here rather than in BillingService on purpose: BillingService
     * already depends on this class, so injecting it back would be a circular
     * dependency. This is a status update, not a billing calculation — no GST
     * engine is involved.
     */
    private function voidOpenInvoices(Order $order, string $to): void
    {
        if (! in_array($to, self::ENDING_STATUSES, true)) {
            return;
        }

        $invoices = $order->invoices()
            ->whereIn('status', self::COLLECTABLE_INVOICE_STATUSES)
            ->get();

        foreach ($invoices as $invoice) {
            if ((float) ($invoice->paid_amount ?? 0) > 0 || $invoice->payments()->exists()) {
                AppLog::billing()->info('Invoice left open on an ending order because money has moved against it', [
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'paid_amount' => $invoice->paid_amount,
                ]);

                continue;
            }

            $versionRecorder = app(InvoiceVersionRecorder::class);
            $before = $versionRecorder->snapshot($invoice);

            $invoice->update([
                'status' => Invoice::STATUS_VOID,
                'notes' => trim((string) $invoice->notes."\nVoided automatically: order {$order->order_number} was {$to}."),
            ]);

            // Financial history: a version only for a real status change.
            if (($before['invoice']['status'] ?? null) !== Invoice::STATUS_VOID) {
                $versionRecorder->record(
                    $invoice,
                    InvoiceVersionRecorder::TYPE_STATUS_CHANGED,
                    $before,
                    "Order {$order->order_number} {$to}: invoice voided",
                );
            }
        }
    }

    /**
     * Provision on the way into active when the operator (or a retry) takes
     * the manual path: pending -> active and failed -> active never touched
     * the provisioning module, so without this an activated order has local
     * rows and no remote resource.
     *
     * Post-commit and best-effort like applyLifecycleEffects: the order stays
     * active either way and a module refusal lands as a `failed`
     * provisioning_events row the operator can retry from the hosting page
     * (HostingController::moduleAction, idempotent by PanelAccount).
     *
     * Skipped for manual products/links and when the service is already live
     * (the advanceAfterPayment path provisioned before this transition, and
     * re-running would duplicate the welcome mail).
     */
    private function maybeAutoProvisionOnActivation(Order $order, string $from, string $to): void
    {
        if ($to !== Order::STATUS_ACTIVE) {
            return;
        }

        if (! in_array($from, [Order::STATUS_PENDING, Order::STATUS_PROVISIONING, Order::STATUS_FAILED], true)) {
            return;
        }

        try {
            // No installed provisioner: advanceAfterPayment already recorded
            // the gap event — running again would only duplicate it.
            if ($this->provisioning->moduleFor($order->product) === null) {
                return;
            }

            if ($this->provisioning->isManual($order->product)) {
                return;
            }

            if ($this->provisioning->alreadyProvisioned($order)) {
                return;
            }

            // The build can outlast the web request, so it runs queued in
            // RunOrderProvisioning; the order stays active either way and a
            // module refusal lands as a provisioning_events row the operator
            // can retry from the hosting page.
            RunOrderProvisioning::dispatch($order->id);
        } catch (\Throwable $e) {
            AppLog::provisioning()->error('Auto-provisioning on order activation failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Run the product's provisioning module for the ending hops.
     *
     * Never throws and never changes the order's status: the transition has
     * already been committed and audited. A module that refuses (panel down,
     * account missing) leaves a `failed` provisioning_events row, which is the
     * operator's cue that the local state and the panel have diverged.
     */
    private function applyLifecycleEffects(Order $order, string $from, string $to, ?string $notes): void
    {
        try {
            if ($to === Order::STATUS_SUSPENDED) {
                RunOrderLifecycleVerb::dispatch($order->id, 'suspend', $notes);
            } elseif ($from === Order::STATUS_SUSPENDED && $to === Order::STATUS_ACTIVE) {
                RunOrderLifecycleVerb::dispatch($order->id, 'unsuspend', $notes);
            } elseif (in_array($to, self::ENDING_STATUSES, true) && in_array($from, self::PROVISIONED_STATUSES, true)) {
                RunOrderLifecycleVerb::dispatch($order->id, 'terminate', $notes);
            } else {
                return;
            }
        } catch (\Throwable $e) {
            // The dispatcher already isolates module failures; this is the
            // belt-and-braces guard so a status change can never 500.
            AppLog::provisioning()->error('Order lifecycle provisioning call failed', [
                'order_id' => $order->id,
                'from' => $from,
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Next billing date for a cycle; null for one-time orders (never re-billed).
     *
     * The anniversary is anchored on the order's START — the day it was
     * bought — plus the cycle. It is NOT the day the order happened to be
     * activated: an order bought on the 1st and activated on the 20th would
     * otherwise renew on the 20th, handing the customer a free period every
     * time activation slips, and the service's billing anniversary would
     * drift away from the purchase date.
     */
    private function nextBillingDate(string $cycle, ?Order $order = null): ?string
    {
        $months = Order::CYCLE_MONTHS[$cycle] ?? 1;

        if ($months <= 0) {
            return null;
        }

        $anchor = $order?->created_at?->copy()->startOfDay() ?? now()->startOfDay();

        return $anchor->addMonths($months)->toDateString();
    }

    /**
     * Whether the state machine allows the given transition (no side effects).
     */
    public function canTransition(Order $order, string $to): bool
    {
        return in_array(strtolower(trim($to)), self::TRANSITIONS[$order->status] ?? [], true);
    }

    // ─────────────────────────── Named helpers ───────────────────────────

    public function markPaid(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_PAID, $notes);
    }

    public function markProvisioning(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_PROVISIONING, $notes);
    }

    public function fail(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_FAILED, $notes);
    }

    public function activate(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_ACTIVE, $notes);
    }

    public function suspend(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_SUSPENDED, $notes);
    }

    public function cancel(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_CANCELLED, $notes);
    }

    public function terminate(Order $order, ?string $notes = null): Order
    {
        return $this->transition($order, Order::STATUS_TERMINATED, $notes);
    }

    /**
     * Advance the order after its invoice is fully paid, following the
     * product's provisioning module:
     *
     *  - 'manual' (and any unrecognized value), or a product-module link set
     *    to Manual → the service awaits manual provisioning: the order moves
     *    paid → provisioning, where an admin completes it through the
     *    existing activate flow (or the hosting page Create button).
     *  - automated modules (see AUTO_PROVISION_MODULES) with an Auto link →
     *    paid → provisioning, then ProvisioningDispatcher resolves the
     *    product's module and calls provision(). Success activates the order
     *    (creating the hosting account and leasing IPs when available; IP
     *    leasing is best-effort and never blocks activation), a module
     *    failure lands it in 'failed'.
     *
     * When no module implements the provisioning capability the order still
     * activates — that is the pre-existing behaviour and the local records
     * (hosting account, IP lease, billing schedule) are genuinely created —
     * but the dispatcher writes a `provisioning_events` row recording that
     * nothing was created remotely, and the status-history note says so.
     * Previously that case was indistinguishable from a real provision.
     *
     * Call with a pending/paid order after markPaid(). Idempotent for
     * orders already past the paid stage.
     */
    public function advanceAfterPayment(Order $order): Order
    {
        $module = $order->product?->provisioning_module ?? 'manual';

        if (in_array($module, self::autoProvisionSlugs(), true) && ! $this->provisioning->isManual($order->product)) {
            try {
                $this->transition($order, Order::STATUS_PROVISIONING, 'Auto-provisioning after invoice payment');

                // The build can outlast the web request, so it runs queued in
                // RunOrderProvisioning, which lands the provisioning ->
                // active/failed hop. The order stays provisioning until the job
                // finishes; a dispatch failure falls into the failure handling
                // below, exactly as a thrown build did.
                RunOrderProvisioning::dispatch($order->refresh()->id);

                return $order->refresh();
            } catch (\Throwable $e) {
                AppLog::provisioning()->error('Auto-provisioning failed after invoice payment', [
                    'order_id' => $order->id,
                    'module' => $module,
                    'error' => $e->getMessage(),
                ]);

                try {
                    // The failed activation rolled back, so the in-memory
                    // status is stale — refresh before marking failed.
                    return $this->transition($order->refresh(), Order::STATUS_FAILED, 'Auto-provisioning failed: '.$e->getMessage());
                } catch (\Throwable $e2) {
                    AppLog::billing()->warning('Order left in provisioning after failed auto-provisioning', [
                        'order_id' => $order->id,
                        'error' => $e2->getMessage(),
                    ]);

                    return $order->refresh();
                }
            }
        }

        // Manual compute (Hyper-V, Proxmox VE, Virtualizor): paid orders
        // activate immediately with a pending hosting account (billing starts at
        // payment). The VM itself is built later via an explicit manual action,
        // so no ServiceInstance is created now and no host is contacted. This
        // branch must NOT call provisioning->run().
        if ($this->isManualComputeProduct($order->product)) {
            $order = $this->transition($order, Order::STATUS_ACTIVE, 'Awaiting manual VM provisioning');
            $this->provisioning->noteAwaitingManualVm($order->fresh());

            return $order->refresh();
        }

        $order = $this->transition($order, Order::STATUS_PROVISIONING, 'Awaiting manual provisioning after invoice payment');

        // Manual products get an event row too, so the provisioning queue in
        // the admin UI shows everything awaiting an operator, not just the
        // automated products.
        $this->provisioning->run($order);

        return $order;
    }

    private function isManualComputeProduct(?Product $product): bool
    {
        return $this->provisioning->isManualComputeProduct($product);
    }
}
