<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductRequest;
use App\Models\Order;
use App\Models\Product;
use App\Services\ProductOptionLinkService;
use App\Services\Provisioning\ProvisioningModuleLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sanctum-protected products REST API (Session 3A.2).
 *
 * Mirrors the reference /api/products endpoints (index/show/store/update/
 * destroy). Reuses the same ProductRequest validation and the same save
 * semantics as the admin ProductController: the `products` row keeps the
 * legacy price/setup_fee/billing_cycle columns (the default cycle) while the
 * full price ladder lives in `product_pricing` rows. Deletion is guarded the
 * same way — products referenced by active/pending orders are rejected.
 */
class ProductController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly ProvisioningModuleLinker $moduleLinker,
        private readonly ProductOptionLinkService $optionLinks,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');
        $groupId = $request->query('group_id');

        $products = Product::query()
            ->with('group:id,name')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->when($groupId !== null && $groupId !== '', fn ($query) => $query->where('product_group_id', $groupId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'data' => $products->map(fn (Product $product) => $this->present($product)),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function store(ProductRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $product = DB::transaction(function () use ($validated) {
            $product = Product::create($this->productData($validated));
            $this->moduleLinker->sync($product, $validated['provisioning_mode'] ?? null);
            $this->savePricing($product, $validated['pricing'] ?? []);
            $this->optionLinks->attachFromPayload($product, $validated['option_groups'] ?? []);

            return $product;
        });

        return response()->json([
            'data' => $this->present($product->fresh()->load(['group', 'pricing']), true),
        ], 201);
    }

    public function show(Product $product): JsonResponse
    {
        $product->load([
            'group',
            'pricing',
            'options' => fn ($query) => $query
                ->with(['values' => fn ($v) => $v->with('pricing')->orderBy('sort_order')])
                ->orderBy('sort_order'),
            'addons' => fn ($query) => $query->orderBy('name'),
        ]);

        return response()->json(['data' => $this->present($product, true)]);
    }

    public function update(ProductRequest $request, Product $product): JsonResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $product, $request) {
            $product->update($this->productData($validated));
            $this->moduleLinker->sync($product, $validated['provisioning_mode'] ?? null);
            $this->savePricing($product, $validated['pricing'] ?? []);
            $this->optionLinks->updateFromPayload($product, $validated['option_links'] ?? [], (array) $request->input('option_links', []));
        });

        return response()->json([
            'data' => $this->present($product->fresh()->load(['group', 'pricing']), true),
        ]);
    }

    public function destroy(Request $request, Product $product): JsonResponse
    {
        $hasOrderHistory = Order::query()
            ->where('product_id', $product->id)
            ->exists();

        if ($hasOrderHistory) {
            $product->update([
                'status' => 'inactive',
                'show_in_order' => false,
            ]);

            return response()->json(['message' => "Product {$product->name} archived (it has order history and cannot be deleted)."]);
        }

        $product->delete(); // cascades to pricing, options, addons, meta

        return response()->json(['message' => "Product {$product->name} deleted."]);
    }

    /**
     * API resource shape (mirrors the reference product fields).
     */
    private function present(Product $product, bool $detailed = false): array
    {
        $data = [
            'id' => $product->id,
            'name' => $product->name,
            'product_group_id' => $product->product_group_id,
            'group_name' => $product->group?->name,
            'description' => $product->description,
            'price' => (float) $product->price,
            'setup_fee' => (float) $product->setup_fee,
            'billing_cycle' => $product->billing_cycle,
            'payment_type' => $product->payment_type,
            'quantity_behaviour' => $product->quantity_behaviour,
            'recurring_cycles_limit' => (int) $product->recurring_cycles_limit,
            'auto_terminate_value' => (int) $product->auto_terminate_value,
            'auto_terminate_unit' => $product->auto_terminate_unit,
            'prorata_enabled' => (bool) $product->prorata_enabled,
            'prorata_date' => $product->prorata_date !== null ? (int) $product->prorata_date : null,
            'prorata_charge_next_month' => (bool) $product->prorata_charge_next_month,
            'provisioning_module' => $product->provisioning_module,
            'product_type' => $product->product_type,
            'server_group_id' => $product->server_group_id,
            'welcome_email_template_id' => $product->welcome_email_template_id,
            'require_domain' => (bool) $product->require_domain,
            'require_public_ip' => (bool) $product->require_public_ip,
            'require_private_ip' => (bool) $product->require_private_ip,
            'show_in_order' => (bool) $product->show_in_order,
            'show_in_affiliate' => (bool) $product->show_in_affiliate,
            'only_admin' => (bool) $product->only_admin,
            'is_bundle' => (bool) $product->is_bundle,
            'sort_order' => $product->sort_order,
            'status' => $product->status,
            'gst_enabled' => (bool) $product->gst_enabled,
            'gst_type' => $product->gst_type,
            'gst_rate' => $product->gst_rate !== null ? (float) $product->gst_rate : null,
            'cgst_rate' => $product->cgst_rate !== null ? (float) $product->cgst_rate : null,
            'sgst_rate' => $product->sgst_rate !== null ? (float) $product->sgst_rate : null,
            'igst_rate' => $product->igst_rate !== null ? (float) $product->igst_rate : null,
            'created_at' => $product->created_at?->toIso8601String(),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];

        if ($detailed) {
            $data['pricing'] = $product->pricing->map(fn ($row) => [
                'billing_cycle' => $row->billing_cycle,
                'setup_fee' => (float) $row->setup_fee,
                'price' => (float) $row->price,
                'promo_price' => $row->promo_price !== null ? (float) $row->promo_price : null,
                'promo_start' => $row->promo_start?->toDateString(),
                'promo_end' => $row->promo_end?->toDateString(),
            ]);

            $data['options'] = $product->options->map(fn ($option) => [
                'id' => $option->id,
                'name' => $option->name,
                'type' => $option->type,
                'sort_order' => $option->sort_order,
                'values' => $option->values->map(fn ($value) => [
                    'id' => $value->id,
                    'label' => $value->label,
                    'sort_order' => $value->sort_order,
                    'pricing' => $value->pricing->map(fn ($pricing) => [
                        'billing_cycle' => $pricing->billing_cycle,
                        'price_modifier' => (float) $pricing->price_modifier,
                    ]),
                ]),
            ]);

            $data['addons'] = $product->addons->map(fn ($addon) => [
                'id' => $addon->id,
                'name' => $addon->name,
                'description' => $addon->description,
                'billing_cycle' => $addon->billing_cycle,
                'setup_fee' => (float) $addon->setup_fee,
                'price' => (float) $addon->price,
                'status' => $addon->status,
            ]);
        }

        return $data;
    }

    /**
     * Map validated input onto the products row (same mapping as the admin
     * ProductController::productData — the legacy price/setup_fee columns
     * mirror the selected default billing cycle).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function productData(array $validated): array
    {
        $pricing = $validated['pricing'] ?? [];
        $cycle = $validated['billing_cycle'];
        $defaultPrice = $pricing[$cycle]['price'] ?? null;
        $defaultSetupFee = $pricing[$cycle]['setup_fee'] ?? null;

        $data = [
            'name' => $validated['name'],
            'product_group_id' => $validated['product_group_id'] ?? null,
            'description' => $validated['description'] ?? null,
            'billing_cycle' => $cycle,
            'payment_type' => $validated['payment_type'] ?? 'recurring',
            'price' => $defaultPrice !== null && $defaultPrice !== '' ? $defaultPrice : 0,
            'setup_fee' => $defaultSetupFee !== null && $defaultSetupFee !== '' ? $defaultSetupFee : 0,
            'quantity_behaviour' => $validated['quantity_behaviour'] ?? 'multiple_services',
            'recurring_cycles_limit' => (int) ($validated['recurring_cycles_limit'] ?? 0),
            'auto_terminate_value' => (int) ($validated['auto_terminate_value'] ?? 0),
            'auto_terminate_unit' => $validated['auto_terminate_unit'] ?? 'days',
            'prorata_enabled' => (bool) ($validated['prorata_enabled'] ?? false),
            'prorata_date' => filled($validated['prorata_date'] ?? null) ? (int) $validated['prorata_date'] : null,
            'prorata_charge_next_month' => (bool) ($validated['prorata_charge_next_month'] ?? false),
            'provisioning_module' => $validated['provisioning_module'],
            'product_type' => $validated['product_type'],
            'server_group_id' => $validated['server_group_id'] ?? null,
            'welcome_email_template_id' => $validated['welcome_email_template_id'] ?? null,
            'require_domain' => (bool) ($validated['require_domain'] ?? false),
            'require_public_ip' => (bool) ($validated['require_public_ip'] ?? false),
            'require_private_ip' => (bool) ($validated['require_private_ip'] ?? false),
            'show_in_order' => (bool) ($validated['show_in_order'] ?? false),
            'show_in_affiliate' => (bool) ($validated['show_in_affiliate'] ?? false),
            'only_admin' => (bool) ($validated['only_admin'] ?? false),
            'is_bundle' => (bool) ($validated['is_bundle'] ?? false),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'status' => $validated['status'],
            'gst_enabled' => (bool) ($validated['gst_enabled'] ?? false),
            'gst_rate' => $validated['gst_rate'] ?? null,
            'gst_type' => $validated['gst_type'],
            'cgst_rate' => $validated['cgst_rate'] ?? null,
            'sgst_rate' => $validated['sgst_rate'] ?? null,
            'igst_rate' => $validated['igst_rate'] ?? null,
        ];

        return $data;
    }

    /**
     * Replace the product's pricing ladder (same as admin ProductController
     * savePricing — reference ProductPricingModel::savePricing).
     *
     * @param  array<string, mixed>  $pricing
     */
    private function savePricing(Product $product, array $pricing): void
    {
        $product->pricing()->delete();

        foreach (Product::BILLING_CYCLES as $cycle => $label) {
            $row = $pricing[$cycle] ?? [];
            $price = $row['price'] ?? null;

            // Skip cycles with no price — 'free' included. The free row is
            // only stored for products that are actually free: their form
            // submits price '0' (a non-empty string), so it survives this
            // filter; a paid product whose Free field was left blank does not
            // get a phantom 0.00 row.
            if ($price === null || $price === '') {
                continue;
            }

            $product->pricing()->create([
                'billing_cycle' => $cycle,
                'setup_fee' => $row['setup_fee'] ?? 0,
                'price' => $price !== null && $price !== '' ? $price : 0,
                'promo_price' => ! empty($row['promo_price']) ? $row['promo_price'] : null,
                'promo_start' => ! empty($row['promo_start']) ? $row['promo_start'] : null,
                'promo_end' => ! empty($row['promo_end']) ? $row['promo_end'] : null,
            ]);
        }
    }
}
