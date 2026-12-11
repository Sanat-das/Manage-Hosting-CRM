<?php

namespace App\Http\Controllers\Client;

use App\Events\OrderCreated;
use App\Http\Controllers\Concerns\SanitizesSessionCart;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductOptionGroupProduct;
use App\Services\Billing\AddOnService;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceVersionRecorder;
use App\Services\InvoiceEmailService;
use App\Services\OptionPricingResolver;
use App\Services\OrderActivityLogger;
use App\Services\OrderConfigSnapshot;
use App\Services\OrderEmailService;
use App\Services\OrderNumberService;
use App\Services\ProductBundlePricingService;
use App\Support\Logging\AppLog;
use App\Support\OptionSelectionRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Client-facing storefront (gap-fillup T1.4; spec: .omo/plans/client-store.md).
 *
 * Lets a client browse the orderable catalog, build a session cart, and place
 * an Order. Mirrors the admin cart ordering path (T1.1): one Order per product
 * line, race-safe numbers from OrderNumberService, pricing resolved through
 * ProductPricing. Orders land in `pending` — payment is a separate flow.
 */
class StoreController extends Controller
{
    use SanitizesSessionCart;

    public function __construct(
        private readonly OrderNumberService $orderNumbers,
        private readonly ProductBundlePricingService $bundlePricing,
        private readonly BillingService $billing,
        private readonly AddOnService $addons,
        private readonly OrderConfigSnapshot $snapshot,
        private readonly OptionPricingResolver $optionPricing,
        private readonly OrderEmailService $orderEmails,
        private readonly InvoiceEmailService $invoiceEmails,
    ) {}

    public function index(): View
    {
        $groups = ProductGroup::with(['products' => fn ($q) => $q
            ->where('status', 'active')
            ->where('show_in_order', true)
            ->where('only_admin', false)
            ->whereHas('group', fn ($q) => $q->whereNotIn('slug', ['domain-registration', 'addons-extras']))
            ->with('pricing')])
            ->orderBy('sort_order')
            ->get();

        $categories = $groups->filter(fn ($g) => $g->products->isNotEmpty());

        return view('client.store.index', compact('categories'));
    }

    public function show(Product $product): View
    {
        abort_unless($product->status === 'active' && $product->show_in_order && ! $product->only_admin, 404);

        $product->load('group', 'pricing');

        // Add-on pickers display the price the customer is actually charged:
        // the per-cycle pricing matrix decides it, so it must travel with the
        // add-ons (the server resolves cycle/price in AddOnService).
        $addons = $this->addons->applicableFor($product)->load('pricing');

        return view('client.store.product', compact('product', 'addons'));
    }

    public function addToCart(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('status', 'active')->where('show_in_order', true)->where('only_admin', 0)],
            'billing_cycle' => ['required', 'string', 'in:'.implode(',', Order::BILLING_CYCLES)],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.Order::MAX_QUANTITY],
            'domain' => ['nullable', 'string', 'max:255'],
            'addons' => ['sometimes', 'array', 'max:20'],
            'addons.*.addon_id' => ['required', 'integer', 'exists:product_addons,id'],
            'addons.*.quantity' => ['required', 'integer', 'min:1', 'max:'.Order::MAX_QUANTITY],
        ]);

        $cart = $this->sanitizeCart();
        $product = Product::find($validated['product_id']);

        // A crafted POST must not buy an unpriced cycle at the default price.
        if ($product !== null) {
            // 'free' is the payment-type marker, not a customer-selectable cycle.
            $pricedCycles = $product->pricing()->where('billing_cycle', '!=', 'free')->pluck('billing_cycle')->all();

            if ($pricedCycles !== []
                && $validated['billing_cycle'] !== 'free'
                && ! in_array($validated['billing_cycle'], $pricedCycles, true)) {
                return back()->withErrors(['billing_cycle' => 'The selected billing cycle is not offered for this product.'])->withInput();
            }

            // The page marks the field required; a crafted POST must not skip it.
            if ($product->require_domain && trim((string) ($validated['domain'] ?? '')) === '') {
                return back()->withErrors(['domain' => 'This product requires a domain.'])->withInput();
            }
        }

        // Server-side defence: an add-on is orderable here only when it is
        // active and scoped to this product (or global). Never trust the form.
        $addonSelections = $this->normalizeAddonSelections($validated['addons'] ?? []);
        if ($addonSelections !== [] && $product !== null) {
            $orderableIds = $this->addons->applicableFor($product)->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($addonSelections as $selection) {
                if (! in_array((int) $selection['addon_id'], $orderableIds, true)) {
                    return back()->withErrors(['addons' => 'The selected add-on is not available for this product.'])->withInput();
                }
            }
        }

        // Single-unit products are sold one unit per order (qty locked to 1);
        // a customer may still buy the product again in later orders.
        $quantity = $product !== null && $product->isSingleUnit() ? 1 : (int) $validated['quantity'];

        // Customer-editable option selections only apply to the product being
        // added itself; bundle products expand into component lines priced by
        // ProductBundlePricingService and expose no customer options here.
        $editableLinks = collect();
        $selections = [];

        if ($product !== null && ! $product->isBundle()) {
            $optionLinks = $product->optionLinks()
                ->with(['group', 'linkValues.pricing', 'unitPricing'])
                ->orderBy('id')
                ->get();

            $editableLinks = $optionLinks->where('customer_editable', true);

            if ($editableLinks->isNotEmpty()) {
                $selections = $this->validateOptionSelections($request, $editableLinks);
            }
        }

        // Bundles expand at add time into component lines priced by
        // ProductBundlePricingService; non-bundle products keep the legacy
        // merge-by-identity behaviour exactly as before.
        if ($product !== null && $product->isBundle()) {
            $quote = $this->bundlePricing->priceFor($product, $validated['billing_cycle']);
            if ($quote === null) {
                return back()
                    ->with('error', "Bundle {$product->name} has no pricing for the ".ucfirst(str_replace('_', ' ', $validated['billing_cycle'])).' cycle.');
            }

            foreach ($quote['line_items'] as $line) {
                $lineQty = max(1, (int) $line['quantity']);
                $cart[] = [
                    'product_id' => $line['product_id'],
                    'billing_cycle' => $validated['billing_cycle'],
                    'quantity' => $lineQty,
                    'domain' => $validated['domain'] ?? null,
                    'unit_price' => round($line['total'] / $lineQty, 2),
                    'total' => round($line['total'], 2),
                    'bundle_id' => $product->id,
                    'bundle_name' => $product->name,
                ];
            }

            session()->put('cart', $cart);

            return redirect()->route('client.store.index')->with('success', "{$product->name} added to cart.");
        }

        $matched = false;
        foreach ($cart as $k => $item) {
            // Two configurations of the same product must never merge: the
            // option selection AND the add-on set join the merge identity.
            if ((int) ($item['product_id'] ?? 0) === $product->id
                && ($item['billing_cycle'] ?? null) === $validated['billing_cycle']
                && ($item['domain'] ?? null) === ($validated['domain'] ?? null)
                && ($item['options'] ?? []) === $selections
                && $this->normalizeAddonSelections($item['addons'] ?? []) === $addonSelections) {
                $cart[$k]['quantity'] += $quantity;
                if (array_key_exists('unit_price', $cart[$k]) && array_key_exists('total', $cart[$k])) {
                    $cart[$k]['total'] = round((float) $cart[$k]['unit_price'] * $cart[$k]['quantity'], 2);
                }
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            $cycle = $validated['billing_cycle'];
            $entry = array_merge($validated, ['quantity' => $quantity]);

            if ($selections !== []) {
                $entry = array_merge($entry, ['options' => $selections]);
            }

            // The add-on set rides on the cart entry (default []) so the
            // resolver can materialize it at order time.
            $entry['addons'] = $addonSelections;

            // Option-carrying lines pin their own unit price (base price +
            // option adjustments) and total, mirroring the bundle-expanded
            // lines, so the cart resolver never re-derives the unmodified base
            // price for the cycle. A line pins a price when the customer chose
            // something OR when the product's own fixed options cost money —
            // a declared "8 GB RAM" is charged whether or not anybody could
            // change it. Free products keep the selection (it may matter for
            // provisioning) but never charge.
            if (($product->payment_type ?? 'recurring') !== 'free') {
                $adjustments = OrderConfigSnapshot::adjustmentsFor($product, $selections, $cycle);
                $adjustment = (float) ($adjustments[$cycle] ?? 0.0);

                if ($selections !== [] || abs($adjustment) >= 0.01) {
                    $unitPrice = OrderConfigSnapshot::formatPrice(
                        $this->baseUnitPrice($product, $cycle),
                        $adjustments,
                        $cycle
                    );

                    $entry = array_merge($entry, [
                        'unit_price' => round($unitPrice, 2),
                        'total' => round($unitPrice * $quantity, 2),
                    ]);
                }
            }

            $cart[] = $entry;
        }

        session()->put('cart', $cart);

        return redirect()->route('client.store.index')->with('success', "{$product->name} added to cart.");
    }

    public function updateCart(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'index' => ['required', 'integer', 'min:0'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.Order::MAX_QUANTITY],
        ]);

        $cart = $this->sanitizeCart();
        if (isset($cart[$validated['index']])) {
            // Single-unit products stay locked to qty 1 regardless of the
            // submitted quantity.
            $entry = $cart[$validated['index']];
            $product = Product::find($entry['product_id'] ?? null);
            $newQty = $product !== null && $product->isSingleUnit() ? 1 : (int) $validated['quantity'];

            $cart[$validated['index']]['quantity'] = $newQty;

            if (array_key_exists('unit_price', $cart[$validated['index']])) {
                $cart[$validated['index']]['total'] = round((float) $cart[$validated['index']]['unit_price'] * $newQty, 2);
            }

            session()->put('cart', $cart);
        }

        return redirect()->route('client.store.cart')->with('success', 'Cart updated.');
    }

    public function removeFromCart(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'index' => ['required', 'integer', 'min:0'],
        ]);

        $cart = $this->sanitizeCart();
        if (isset($cart[$validated['index']])) {
            unset($cart[$validated['index']]);
            session()->put('cart', array_values($cart));
        }

        return redirect()->route('client.store.cart')->with('success', 'Item removed from cart.');
    }

    public function cart(): View
    {
        $items = $this->resolveCartItems($this->sanitizeCart());

        foreach ($items as $item) {
            foreach ($this->addons->previewLinesFor($item['product'], $item['cycle'], $item['addons'] ?? []) as $preview) {
                $items[] = $preview;
            }
        }

        return view('client.store.cart', compact('items'));
    }

    public function checkout(): View|RedirectResponse
    {
        $items = $this->resolveCartItems($this->sanitizeCart());
        if ($items === []) {
            return redirect()->route('client.store.cart')->with('error', 'Your cart is empty.');
        }

        foreach ($items as $item) {
            foreach ($this->addons->previewLinesFor($item['product'], $item['cycle'], $item['addons'] ?? []) as $preview) {
                $items[] = $preview;
            }
        }

        return view('client.store.checkout', compact('items'));
    }

    public function placeOrder(Request $request): RedirectResponse
    {
        $items = $this->resolveCartItems($this->sanitizeCart());
        if ($items === []) {
            return back()->withErrors(['cart' => 'Your cart is empty — nothing to order.']);
        }

        $customer = $request->user()->customer;
        if ($customer === null) {
            return back()->withErrors(['cart' => 'No customer account linked. Contact support.']);
        }

        try {
            $orders = DB::transaction(function () use ($items, $customer) {
                $created = [];
                foreach ($items as $item) {
                    // Provisioning delivers one service per order. A
                    // multiple-services quantity therefore becomes that many
                    // one-unit orders; scaling quantity stays one order whose
                    // price is multiplied.
                    $units = $this->unitsFor($item);

                    for ($unit = 0; $unit < $units; $unit++) {
                        $quantity = $units > 1 ? 1 : (int) $item['quantity'];
                        $lineTotal = $units > 1 ? round((float) $item['unit_price'], 2) : (float) $item['total'];

                        $order = Order::create([
                            'customer_id' => $customer->id,
                            'product_id' => $item['product']->id,
                            'order_number' => $this->orderNumbers->next(),
                            'billing_cycle' => $item['cycle'],
                            'quantity' => $quantity,
                            'total' => $lineTotal,
                            'status' => Order::STATUS_PENDING,
                            'domain_name' => $item['domain'] ?? null,
                        ]);

                        $parentItem = OrderItem::create([
                            'order_id' => $order->id,
                            'product_id' => $item['product']->id,
                            'product_name' => $item['product']->name,
                            'billing_cycle' => $item['cycle'],
                            'domain_name' => $item['domain'] ?? null,
                            'recurring_cycles_limit' => (int) ($item['product']->recurring_cycles_limit ?? 0),
                            'billing_cycles_count' => (Order::CYCLE_MONTHS[$item['cycle']] ?? 0) > 0 ? 1 : 0,
                            'quantity' => $quantity,
                            'unit_price' => $item['unit_price'],
                            'total' => $lineTotal,
                            'config_options' => $this->snapshot->capture($item['product'], null, $item['options'] ?? [], $item['cycle']),
                        ]);

                        // Order-time add-on selections become their own order
                        // items BEFORE the draft invoice is created below.
                        $this->addons->materialize($order, $parentItem, $item['addons'] ?? []);

                        // The add-on rows above are billable lines too: the order
                        // total is the sum of ALL its rows (relation query, so it
                        // never depends on a loaded relation).
                        $order->update(['total' => round((float) $order->items()->sum('total'), 2)]);

                        // Draft invoice via the shared GST engine, same convention
                        // as the admin order form / admin cart — the customer's
                        // order is immediately billable.
                        $order->load('items');
                        $invoice = $this->billing->createInvoiceForOrder($order);

                        // Customer-facing trail: the storefront writes the same
                        // order_created row as the other entry points.
                        OrderActivityLogger::created($order);

                        $created[] = [$order, $invoice];
                    }
                }

                return $created;
            });
        } catch (\Throwable $e) {
            AppLog::billing()->error('Order placement failed', ['exception' => $e, 'customer_id' => $customer->id]);

            return back()->withErrors(['error' => 'Could not place your order. Please try again or contact support.']);
        }

        session()->forget('cart');

        // Everything below is post-commit and best-effort: the order exists and
        // the customer must reach the confirmation page even if the mail
        // transport or a notification listener is broken. Placing an order used
        // to be completely silent — no event, no email — so the customer never
        // learned an invoice was waiting and no admin was told a sale had come
        // in.
        foreach ($orders as [$order, $invoice]) {
            $this->announcePlacedOrder($order, $invoice);
        }

        [$confirm] = $orders[0];

        return redirect()->route('client.store.confirmation', $confirm)->with('success', 'Order placed.');
    }

    /**
     * Notify everyone who needs to know about a freshly placed storefront
     * order: the OrderCreated event (customer + admin database notifications,
     * preference-gated by the listener), the order confirmation email, and the
     * invoice email — which also moves the invoice out of `draft`, so the
     * customer is not left with an invoice nobody ever told them about.
     *
     * Each step is isolated: a missing email template or a dead SMTP host must
     * not cost the customer their confirmation page.
     */
    private function announcePlacedOrder(Order $order, Invoice $invoice): void
    {
        $order->loadMissing('customer.user', 'product');

        try {
            OrderCreated::dispatch($order);
        } catch (\Throwable $e) {
            AppLog::billing()->error('Order placed notification failed', ['exception' => $e, 'order_id' => $order->id]);
        }

        try {
            $this->orderEmails->send($order);
        } catch (\Throwable $e) {
            AppLog::billing()->error('Order confirmation email failed', ['exception' => $e, 'order_id' => $order->id]);
        }

        try {
            $invoice->loadMissing('customer.user', 'order');

            // A draft invoice the customer has been emailed is, by definition,
            // sent — the same convention the admin invoice page applies.
            if ($this->invoiceEmails->send($invoice) && $invoice->isDraft()) {
                DB::transaction(function () use ($invoice): void {
                    $versionRecorder = app(InvoiceVersionRecorder::class);
                    $before = $versionRecorder->snapshot($invoice);

                    $invoice->update(['status' => Invoice::STATUS_SENT]);

                    // Financial history: the send is an immutable version.
                    if (($before['invoice']['status'] ?? null) !== Invoice::STATUS_SENT) {
                        $versionRecorder->record(
                            $invoice,
                            InvoiceVersionRecorder::TYPE_STATUS_CHANGED,
                            $before,
                            'Invoice sent to customer',
                        );
                    }
                });
            }
        } catch (\Throwable $e) {
            AppLog::billing()->error('Order invoice email failed', ['exception' => $e, 'invoice_id' => $invoice->id]);
        }
    }

    public function confirmation(Order $order): View
    {
        $customerId = auth()->user()?->customer?->id;
        abort_unless($customerId !== null && (int) $order->customer_id === (int) $customerId, 403);

        $order->load('items.product');

        return view('client.store.confirmation', compact('order'));
    }

    /**
     * Resolve session cart entries into product lines with price/total.
     *
     * Each line carries a `config_options` preview of the product's option
     * configuration (via OrderConfigSnapshot) for display on the cart page —
     * no schema change, purely view-facing.
     *
     * @param  array<int, array<string, mixed>>  $cart
     * @return array<int, array{product: Product, cycle: string, quantity: int, unit_price: float, total: float, domain: ?string, options: array, addons: array, config_options: array}>
     */
    /**
     * How many one-service orders a cart line becomes. Scaling quantity is
     * one service priced per unit; every other behaviour is one order per
     * unit, because provisioning delivers one service per order.
     *
     * @param  array<string, mixed>  $item
     */
    private function unitsFor(array $item): int
    {
        // Bundle-expanded lines are pinned components of one bundle service:
        // their quantity is part of that service, not a count of services.
        if (! empty($item['pinned'])) {
            return 1;
        }

        $product = $item['product'] ?? null;

        if ($product !== null && ($product->quantity_behaviour ?? 'multiple_services') === 'scaling') {
            return 1;
        }

        return max(1, (int) ($item['quantity'] ?? 1));
    }

    private function resolveCartItems(array $cart): array
    {
        $items = [];
        foreach ($cart as $entry) {
            $product = Product::query()
                ->where('status', 'active')
                ->where('show_in_order', true)
                ->where('only_admin', false)
                ->find($entry['product_id'] ?? null);
            if ($product === null) {
                continue;
            }

            $cycle = $entry['billing_cycle'] ?? 'monthly';
            if (! in_array($cycle, Order::BILLING_CYCLES, true)) {
                $cycle = 'monthly';
            }

            $quantity = max(1, (int) ($entry['quantity'] ?? 1));

            // Bundle-expanded lines carry a precomputed price (T4.4) and an
            // explicit quantity/total — use them verbatim so component lines
            // sum exactly to the bundle price. The single-unit clamp below
            // would collapse a 3-unit component to 1 and under-bill it.
            if (array_key_exists('unit_price', $entry)) {
                $unitPrice = (float) $entry['unit_price'];
                $resolvedTotal = (float) ($entry['total'] ?? round($unitPrice * $quantity, 2));

                $items[] = [
                    'product' => $product,
                    'cycle' => $cycle,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'total' => $resolvedTotal,
                    'pinned' => true,
                    'domain' => $entry['domain'] ?? null,
                    'options' => $entry['options'] ?? [],
                    'addons' => $entry['addons'] ?? [],
                    'config_options' => $this->snapshot->capture($product, null, $entry['options'] ?? [], $cycle),
                ];

                continue;
            }

            // Single-unit products are one unit per order. Pinned bundle lines
            // returned above, so this never collapses a bundle component.
            if ($product->isSingleUnit()) {
                $quantity = 1;
            }

            $pricing = $product->pricing()->where('billing_cycle', $cycle)->first();

            // Stale/tampered cart: never bill the default-cycle price for a
            // cycle the product does not sell.
            if ($pricing === null && $product->pricing()->exists()) {
                $cycle = (string) ($product->billing_cycle ?? 'monthly');
                $pricing = $product->pricing()->where('billing_cycle', $cycle)->first();
            }

            $unitPrice = (float) ($pricing?->price ?? $product->price ?? 0);

            // Lines reaching this branch pinned no price at add time — a cart
            // seeded directly, or one predating the option pricing. Resolve
            // the options now rather than billing the bare catalog price;
            // free products keep their selections but never charge.
            if (($product->payment_type ?? 'recurring') !== 'free') {
                $unitPrice += $this->optionPricing->adjustment($product, $entry['options'] ?? [], $cycle);
            }

            $items[] = [
                'product' => $product,
                'cycle' => $cycle,
                'quantity' => $quantity,
                'unit_price' => round($unitPrice, 2),
                'total' => round($unitPrice * $quantity, 2),
                'domain' => $entry['domain'] ?? null,
                'options' => $entry['options'] ?? [],
                'addons' => $entry['addons'] ?? [],
                'config_options' => $this->snapshot->capture($product, null, $entry['options'] ?? [], $cycle),
            ];
        }

        return $items;
    }

    /**
     * Validate the submitted option selections for a product's editable links.
     *
     * Rules follow each option group's input type; an invalid payload aborts
     * with the standard validation redirect (back + errors + old input). Only
     * editable links are validated — informational links are ignored, and any
     * hidden payload for them is dropped from the returned selections.
     *
     * @param  Collection<int, ProductOptionGroupProduct>  $editableLinks
     * @return array<string, mixed> validated selections keyed by link id
     */
    private function validateOptionSelections(Request $request, Collection $editableLinks): array
    {
        // Shared per-type rules (also used by the admin order form).
        $rules = OptionSelectionRules::forLinks($editableLinks, 'options');

        return $request->validate($rules)['options'] ?? [];
    }

    /**
     * Normalize an add-on selection set for storage and merge comparison:
     * integer-cast, keyed shape, sorted by addon_id (order-insensitive).
     *
     * @param  array<int, array<string, mixed>>  $selections
     * @return array<int, array{addon_id: int, quantity: int}>
     */
    private function normalizeAddonSelections(array $selections): array
    {
        $normalized = array_map(fn (array $selection) => [
            'addon_id' => (int) ($selection['addon_id'] ?? 0),
            'quantity' => max(1, (int) ($selection['quantity'] ?? 1)),
        ], array_values($selections));

        usort($normalized, fn (array $a, array $b) => $a['addon_id'] <=> $b['addon_id']);

        // One row per add-on: a duplicated selection would bill the add-on
        // twice and create two recurring rows for one service.
        $deduped = [];
        foreach ($normalized as $selection) {
            if ($selection['addon_id'] <= 0 || isset($deduped[$selection['addon_id']])) {
                continue;
            }

            $deduped[$selection['addon_id']] = $selection;
        }

        return array_values($deduped);
    }

    /**
     * The product's base unit price for a billing cycle — the same source the
     * cart resolver uses (product_pricing row, falling back to products.price).
     */
    private function baseUnitPrice(Product $product, string $cycle): float
    {
        $pricing = $product->pricing()->where('billing_cycle', $cycle)->first();

        return (float) ($pricing?->price ?? $product->price ?? 0);
    }
}
