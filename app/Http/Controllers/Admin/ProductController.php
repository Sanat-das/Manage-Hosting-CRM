<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\Integrations\Capabilities\ProvisioningModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProductRequest;
use App\Models\EmailTemplate;
use App\Models\HostingAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductModule;
use App\Models\ProductOptionGroup;
use App\Models\ProductUpgradePath;
use App\Models\ServerGroup;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Modules\ModuleManager;
use App\Services\ProductOptionLinkService;
use App\Services\Provisioning\ComputeTemplateCatalog;
use App\Services\Provisioning\HypervTemplateCatalog;
use App\Services\Provisioning\ModuleRequiredOptions;
use App\Services\Provisioning\ProvisioningModuleLinker;
use App\Services\Provisioning\ProxmoxTemplateCatalog;
use App\Settings\BillingSettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin product management (CRUD + groups + multi-cycle pricing +
 * configurable options + addons).
 *
 * Ported from the reference CRM:
 * - the `products` row keeps the legacy price/setup_fee/billing_cycle columns
 *   (the default cycle), while the full price ladder lives in
 *   `product_pricing` rows (term months + price + promo).
 * - deletion is guarded: products referenced by active/pending orders cannot
 *   be deleted (decisions.md #10).
 */
class ProductController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly ProductOptionLinkService $optionLinks,
        private readonly ProvisioningModuleLinker $moduleLinker,
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');
        $groupId = $request->query('group_id');

        $products = Product::query()
            ->with('group')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->when($groupId !== null && $groupId !== '', fn ($query) => $query->where('product_group_id', $groupId))
            ->withCount('orders')
            ->gridSort([
                'name' => 'name',
                'group' => 'product_group_id',
                'price' => 'price',
                'billing_cycle' => 'billing_cycle',
                'status' => 'status',
                'created_at' => 'created_at',
                'sort_order' => 'sort_order',
            ])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $groups = ProductGroup::query()->orderBy('sort_order')->orderBy('name')->get();

        return view('admin.products.index', array_merge(compact('products', 'search', 'status', 'groupId', 'groups'), [
            'productTypes' => $this->productTypeLabels(),
        ]));
    }

    public function create(): View
    {
        $availableGroups = ProductOptionGroup::query()
            ->with('values.pricing')
            ->orderBy('name')
            ->get();

        return view('admin.products.create', array_merge([
            'availableGroups' => $availableGroups,
        ], $this->formData()));
    }

    public function store(ProductRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $product = DB::transaction(function () use ($validated) {
                $product = Product::create($this->productData($validated));
                $this->moduleLinker->sync($product, $validated['provisioning_mode'] ?? null);
                $this->savePricing($product, $validated['pricing'] ?? []);
                $this->attachOptionGroups($product, $validated['option_groups'] ?? []);

                return $product;
            });
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['error' => 'Could not create product: '.$e->getMessage()]);
        }

        return redirect()
            ->route('admin.products.show', $product)
            ->with('success', "Product {$product->name} created.");
    }

    public function show(Product $product): View
    {
        $product->load([
            'group',
            'pricing',
            'options' => fn ($query) => $query
                ->with(['values' => fn ($v) => $v->with('pricing')->orderBy('sort_order')])
                ->orderBy('sort_order'),
            'addons' => fn ($query) => $query->orderBy('name'),
            'optionLinks.linkValues.pricing',
            'optionLinks.unitPricing',
            'moduleLinks',
        ]);

        $registry = app(IntegrationRegistry::class);
        $linkableModules = $this->linkablePluginModules();

        return view('admin.products.show', array_merge(compact('product', 'linkableModules', 'registry'), [
            'productTypes' => $this->productTypeLabels(),
        ]));
    }

    public function edit(Product $product): View
    {
        $product->load(['group', 'pricing', 'optionLinks.linkValues.pricing', 'optionLinks.unitPricing', 'options', 'moduleLinks', 'optionLinks.group']);

        $availableGroups = ProductOptionGroup::query()->orderBy('name')->get();
        $registry = app(IntegrationRegistry::class);
        $linkableModules = $this->linkablePluginModules();
        $missingRequiredOptionKeys = $this->missingRequiredOptionKeys($product);

        // Builtin links already stored on the product (e.g. a leftover cPanel
        // link on a custom product). The plugin cards never show these, so
        // surface them with a toggle instead of leaving them invisible.
        $primaryModuleSlug = ProductModule::parseSelection((string) ($product->provisioning_module ?? ''))['slug'];
        /** @var list<array{slug: string, name: string, enabled: bool, mode: string, isPrimary: bool}> $builtinLinks */
        $builtinLinks = $product->moduleLinks
            ->filter(fn (ProductModule $link): bool => $registry->has((string) $link->module_slug))
            ->map(fn (ProductModule $link): array => [
                'slug' => (string) $link->module_slug,
                'name' => $registry->nameFor((string) $link->module_slug),
                'enabled' => (bool) $link->enabled,
                'mode' => (string) ($link->provisioning_mode ?? ProductModule::PROVISIONING_MODE_AUTO),
                'isPrimary' => (string) $link->module_slug === $primaryModuleSlug,
            ])
            ->values()
            ->all();

        // Per-product upgrade/downgrade targets — the same rows the standalone
        // product-upgrades page manages globally, shown here for this product.
        $upgradePaths = $product->upgradePaths()->with('toProduct')->orderBy('to_product_id')->get();
        $upgradeTargets = Product::query()
            ->where('status', 'active')
            ->where('id', '!=', $product->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        // Hyper-V per-product template restriction data (additive, isolated from WIP)
        $hypervUnionOptions = HypervTemplateCatalog::unionOptions();
        $hypervLink = $product->moduleLinks->firstWhere('module_slug', 'hyperv');
        $hypervAllowedTemplates = [];
        if ($hypervLink) {
            try {
                $decrypted = $registry->decryptConfigFor('hyperv', is_array($hypervLink->config) ? $hypervLink->config : []);
                $raw = $decrypted['allowed_templates'] ?? [];
                $hypervAllowedTemplates = HypervTemplateCatalog::sanitizeAllowed(is_array($raw) ? $raw : []);
            } catch (\Throwable) {
                $hypervAllowedTemplates = [];
            }
        }
        $hypervIsHypervProduct = trim((string) ($product->provisioning_module ?? '')) === 'hyperv' || ($hypervLink && (bool) $hypervLink->enabled);
        $hypervHasLink = $hypervLink !== null;

        // Proxmox VE per-product template restriction data (mirrors Hyper-V).
        $proxmoxUnionOptions = ProxmoxTemplateCatalog::unionOptions();
        $proxmoxLink = $product->moduleLinks->firstWhere('module_slug', 'proxmox');
        $proxmoxAllowedTemplates = [];
        if ($proxmoxLink) {
            try {
                $decrypted = $registry->decryptConfigFor('proxmox', is_array($proxmoxLink->config) ? $proxmoxLink->config : []);
                $raw = $decrypted['allowed_templates'] ?? [];
                $proxmoxAllowedTemplates = ProxmoxTemplateCatalog::sanitizeAllowed(is_array($raw) ? $raw : []);
            } catch (\Throwable) {
                $proxmoxAllowedTemplates = [];
            }
        }
        $proxmoxIsProxmoxProduct = trim((string) ($product->provisioning_module ?? '')) === 'proxmox' || ($proxmoxLink && (bool) $proxmoxLink->enabled);
        $proxmoxHasLink = $proxmoxLink !== null;

        // Virtualizor per-product OS-template restriction (same shared card).
        $virtualizorUnionOptions = ComputeTemplateCatalog::unionOptions('virtualizor');
        $virtualizorLink = $product->moduleLinks->firstWhere('module_slug', 'virtualizor');
        $virtualizorAllowedTemplates = [];
        if ($virtualizorLink) {
            try {
                $decrypted = $registry->decryptConfigFor('virtualizor', is_array($virtualizorLink->config) ? $virtualizorLink->config : []);
                $raw = $decrypted['allowed_templates'] ?? [];
                $virtualizorAllowedTemplates = ComputeTemplateCatalog::sanitizeAllowed('virtualizor', is_array($raw) ? $raw : []);
            } catch (\Throwable) {
                $virtualizorAllowedTemplates = [];
            }
        }
        $virtualizorIsVirtualizorProduct = trim((string) ($product->provisioning_module ?? '')) === 'virtualizor' || ($virtualizorLink && (bool) $virtualizorLink->enabled);
        $virtualizorHasLink = $virtualizorLink !== null;

        // Product-level default template per compute module (Proxmox VE,
        // Virtualizor; Hyper-V has no such field). The picker cannot know which
        // server a service lands on, so it offers the union across active
        // servers — the same set provisioning validates against.
        $computeTemplateDefaults = [];
        foreach ($product->moduleLinks as $link) {
            $slug = strtolower(trim((string) ($link->module_slug ?? '')));
            $templateKey = ComputeTemplateCatalog::templateKey($slug);

            if (! (bool) $link->enabled || $templateKey === null) {
                continue;
            }

            $schema = $registry->configSchemaFor($slug);
            $hasField = collect($schema['fields'] ?? [])->contains(
                static fn (array $field): bool => (string) ($field['key'] ?? '') === $templateKey,
            );

            if (! $hasField) {
                continue;
            }

            try {
                $cfg = $registry->decryptConfigFor($slug, is_array($link->config) ? $link->config : []);
            } catch (\Throwable) {
                $cfg = [];
            }

            $computeTemplateDefaults[$slug] = [
                'slug' => $slug,
                'name' => $registry->nameFor($slug),
                'templateKey' => $templateKey,
                'templateLabel' => ComputeTemplateCatalog::templateLabel($slug),
                'options' => ComputeTemplateCatalog::unionOptions($slug),
                'current' => (string) ($cfg[$templateKey] ?? ''),
                'saveUrl' => route('admin.products.modules.template-default', [$product, $slug]),
                // The card is an Auto-mode concern: a Manual product picks its
                // template when the operator builds the VM, so the card stays
                // hidden until Auto is selected.
                'mode' => (string) ($link->provisioning_mode ?? 'auto'),
            ];
        }

        $formData = $this->formData();

        // Stored references must stay selectable even when their row is now
        // inactive: a missing option makes the browser pick the first one and
        // a save silently rewrites the field.
        if ($product->server_group_id !== null && $formData['serverGroups']->doesntContain('id', $product->server_group_id)) {
            $formData['serverGroups'] = $formData['serverGroups']
                ->push(ServerGroup::find($product->server_group_id))
                ->filter()
                ->sortBy('name')
                ->values();
        }

        if ($product->welcome_email_template_id !== null && $formData['emailTemplates']->doesntContain('id', $product->welcome_email_template_id)) {
            $formData['emailTemplates'] = $formData['emailTemplates']
                ->push(EmailTemplate::find($product->welcome_email_template_id))
                ->filter()
                ->sortBy('name')
                ->values();
        }

        $moduleSelection = $product->provisioningSelection();

        if ($moduleSelection !== '' && ! array_key_exists($moduleSelection, $formData['provisioningModules'])) {
            $formData['provisioningModules'][$moduleSelection] = $registry->nameFor(explode('|', $moduleSelection, 2)[0]).' (inactive)';
        }

        return view('admin.products.edit', array_merge([
            'product' => $product,
            'availableGroups' => $availableGroups,
            'linkableModules' => $linkableModules,
            'builtinLinks' => $builtinLinks,
            'registry' => $registry,
            'missingRequiredOptionKeys' => $missingRequiredOptionKeys,
            'upgradePaths' => $upgradePaths,
            'upgradeTargets' => $upgradeTargets,
            'hypervUnionOptions' => $hypervUnionOptions,
            'hypervAllowedTemplates' => $hypervAllowedTemplates,
            'hypervIsHypervProduct' => $hypervIsHypervProduct,
            'hypervHasLink' => $hypervHasLink,
            'hypervLink' => $hypervLink,
            'proxmoxUnionOptions' => $proxmoxUnionOptions,
            'proxmoxAllowedTemplates' => $proxmoxAllowedTemplates,
            'proxmoxIsProxmoxProduct' => $proxmoxIsProxmoxProduct,
            'proxmoxHasLink' => $proxmoxHasLink,
            'proxmoxLink' => $proxmoxLink,
            'virtualizorUnionOptions' => $virtualizorUnionOptions,
            'virtualizorAllowedTemplates' => $virtualizorAllowedTemplates,
            'virtualizorIsVirtualizorProduct' => $virtualizorIsVirtualizorProduct,
            'virtualizorHasLink' => $virtualizorHasLink,
            'computeTemplateDefaults' => $computeTemplateDefaults,
        ], $formData));
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        $validated = $request->validated();

        try {
            DB::transaction(function () use ($validated, $request, $product) {
                $product->update($this->productData($validated));
                $this->moduleLinker->sync($product, $validated['provisioning_mode'] ?? null);
                $this->savePricing($product, $validated['pricing'] ?? []);
                $this->updateOptionLinks($request, $product, $validated['option_links'] ?? []);
            });
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['error' => 'Could not update product: '.$e->getMessage()]);
        }

        // Stay on the edit page after saving (the header Save button's form
        // re-renders here) and restore the tab the user was editing.
        return redirect()
            ->route('admin.products.edit', $product)
            ->with('success', "Product {$product->name} updated.")
            ->with('active_tab', $request->input('active_tab', 'details'));
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        $hasOrderHistory = Order::query()
            ->where('product_id', $product->id)
            ->exists();

        // A hosting account outlives the product row (no FK), so deleting it
        // would leave accounts pointing at nothing and 500 their pages.
        $hasHostingAccounts = HostingAccount::query()
            ->where('product_id', $product->id)
            ->exists();

        if ($hasOrderHistory || $hasHostingAccounts) {
            $product->update([
                'status' => 'inactive',
                'show_in_order' => false,
            ]);

            $why = $hasOrderHistory ? 'order history' : 'linked hosting accounts';

            return redirect()
                ->route('admin.products.index')
                ->with('success', "Product {$product->name} archived (it has {$why} and cannot be deleted).");
        }

        $product->delete(); // cascades to pricing, options, addons, meta

        return redirect()
            ->route('admin.products.index')
            ->with('success', "Product {$product->name} deleted.");
    }

    /**
     * Add an upgrade/downgrade target for this product from the edit page's
     * Upgrade Paths tab. The (from, to) pair is unique at the DB level, so a
     * duplicate is surfaced as a friendly validation error rather than a 500.
     */
    public function storeUpgradePath(Request $request, Product $product): RedirectResponse
    {
        try {
            $validated = $request->validate([
                'to_product_id' => ['required', 'integer', 'exists:products,id', Rule::notIn([$product->id])],
                // The tab's add forms carry a hidden direction matching their
                // column (upgrade / downgrade) — the column heading IS the
                // direction, so no selector is rendered. The standalone
                // product-upgrades page still offers the full select incl. both.
                'direction' => ['required', 'in:upgrade,downgrade'],
            ]);
        } catch (ValidationException $e) {
            // Re-open the tab so the error is visible (the automatic redirect
            // would otherwise drop back to the default Details tab).
            return redirect()
                ->route('admin.products.edit', $product)
                ->withInput()
                ->withErrors($e->errors())
                ->with('active_tab', 'upgrade-paths');
        }

        try {
            $product->upgradePaths()->create([
                'to_product_id' => $validated['to_product_id'],
                'enabled' => true,
                'direction' => $validated['direction'],
            ]);
        } catch (QueryException) {
            return redirect()
                ->route('admin.products.edit', $product)
                ->withInput()
                ->withErrors(['to_product_id' => 'This upgrade path already exists.'])
                ->with('active_tab', 'upgrade-paths');
        }

        return redirect()
            ->route('admin.products.edit', $product)
            ->with('active_tab', 'upgrade-paths')
            ->with('success', 'Upgrade path added.');
    }

    /**
     * Remove an upgrade/downgrade target from this product. Scoped to the
     * product in the URL: a path belonging to another product 404s rather than
     * deleting it.
     */
    public function destroyUpgradePath(Product $product, ProductUpgradePath $productUpgradePath): RedirectResponse
    {
        abort_unless((int) $productUpgradePath->from_product_id === (int) $product->id, 404);

        $productUpgradePath->delete();

        return redirect()
            ->route('admin.products.edit', $product)
            ->with('active_tab', 'upgrade-paths')
            ->with('success', 'Upgrade path removed.');
    }

    /**
     * Modules linkable in the product UI. The six provisioning integrations
     * are builtins configured on the Details tab (provisioning module +
     * server group), so the product Modules sections only manage plugins.
     *
     * @return array<int, array{slug: string, name: string, group: string, builtin: bool}>
     */
    private function linkablePluginModules(): array
    {
        return array_values(array_filter(
            app(IntegrationRegistry::class)->linkableModules(),
            static fn (array $module): bool => ! ($module['builtin'] ?? false),
        ));
    }

    /**
     * Shared select-list data for the create/edit forms.
     *
     * Each builtin provisioner gets two entries — Auto and Manual — so the
     * operator picks the mode in the same dropdown as the module. Manual means
     * no provisioning on order; the account/VM is built later from the hosting
     * page. `manual`/`custom` stay mode-less.
     *
     * @return array<string, mixed>
     */
    private function formData(): array
    {
        $registry = app(IntegrationRegistry::class);
        $provisioningModules = [];

        foreach ($registry->slugs() as $slug) {
            $name = $registry->nameFor($slug);

            if (! $registry->instanceFor($slug) instanceof ProvisioningModule) {
                $provisioningModules[$slug] = $name;

                continue;
            }

            $provisioningModules[$slug.'|'.ProductModule::PROVISIONING_MODE_AUTO] = $name.' — Auto';
            $provisioningModules[$slug.'|'.ProductModule::PROVISIONING_MODE_MANUAL] = $name.' — Manual';
        }

        // Active plugin modules that can provision are primary-module choices
        // too; the dispatcher already resolves plugin slugs.
        try {
            $manager = app(ModuleManager::class);

            foreach ($manager->active() as $module) {
                $slug = strtolower(trim((string) $module->slug));

                if ($slug === '' || $registry->has($slug) || $manager->capabilityInstance($module, 'provisioning') === null) {
                    continue;
                }

                $name = (string) $module->name;
                $provisioningModules[$slug.'|'.ProductModule::PROVISIONING_MODE_AUTO] = $name.' — Auto';
                $provisioningModules[$slug.'|'.ProductModule::PROVISIONING_MODE_MANUAL] = $name.' — Manual';
            }
        } catch (\Throwable) {
            // Builtins still render.
        }

        $provisioningModules['manual'] = 'Manual (no module)';
        $provisioningModules['custom'] = 'Custom';

        $productTypes = $this->productTypeLabels();
        $productTypesByModule = [];

        foreach (array_keys($provisioningModules) as $key) {
            $slug = explode('|', (string) $key, 2)[0];
            $productTypesByModule[$slug] = $registry->productTypesFor($slug);
        }

        $productTypesByModule['manual'] = Product::PRODUCT_TYPES;
        $productTypesByModule['custom'] = Product::PRODUCT_TYPES;

        return [
            'cycles' => Product::BILLING_CYCLES,
            'defaultCycles' => Product::DEFAULT_CYCLES,
            'provisioningModules' => $provisioningModules,
            'productTypes' => $productTypes,
            'productTypesByModule' => $productTypesByModule,
            'gstTypes' => Product::GST_TYPES,
            'currency' => app(BillingSettings::class)->currency,
            'groups' => ProductGroup::query()->orderBy('sort_order')->orderBy('name')->get(),
            'serverGroups' => ServerGroup::query()->where('status', 'active')->orderBy('name')->get(),
            'emailTemplates' => EmailTemplate::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * Canonical product type => human label. The single label map shared by
     * the create/edit selects and the show/index pages.
     *
     * @return array<string, string>
     */
    private function productTypeLabels(): array
    {
        $labels = [];

        foreach (Product::PRODUCT_TYPES as $type) {
            $labels[$type] = ucwords(str_replace('_', ' ', $type));
        }

        return $labels;
    }

    /**
     * Map validated input onto the products row. The legacy price / setup_fee
     * columns mirror the selected default billing cycle.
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
     * Replace the product's pricing ladder (reference: ProductPricingModel::savePricing).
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

    /**
     * Attach the option groups selected on the create page. The payload is
     * keyed by group id: checked groups carry a `selected` flag plus either
     * per-cycle unit pricing (continuous) or per-value pricing keyed by the
     * GROUP value id (discrete — the link rows don't exist until attach runs).
     *
     * @param  array<string, array<string, mixed>>  $optionGroups
     */
    private function attachOptionGroups(Product $product, array $optionGroups): void
    {
        $this->optionLinks->attachFromPayload($product, $optionGroups);
    }

    /**
     * Apply the per-link option payloads submitted with the product update
     * form: every rendered link card submits its configuration, and each is
     * saved atomically inside the product transaction.
     *
     * @param  array<string, array<string, mixed>>  $optionLinks  link id => payload
     */
    private function updateOptionLinks(Request $request, Product $product, array $optionLinks): void
    {
        // The raw shape keeps the positional value ids validated() strips.
        $this->optionLinks->updateFromPayload($product, $optionLinks, (array) $request->input('option_links', []));
    }

    /**
     * Missing required option group keys for the product's effective provisioning module.
     *
     * Warning only — matches OptionSelectionRules checkout enforcement (no blocking).
     * Single source of truth is ModuleRequiredOptions::missingKeysFor().
     *
     * @return list<string>
     */
    private function missingRequiredOptionKeys(Product $product): array
    {
        $attachedKeys = $product->optionLinks
            ->map(fn ($link) => strtolower(trim((string) ($link->group?->key ?? ''))))
            ->filter()
            ->values()
            ->all();

        // Prefer the canonical map; fall back to missingKeys(Product) union
        // (provisioning_module + enabled moduleLinks) when available.
        if (class_exists(ModuleRequiredOptions::class)) {
            if (method_exists(ModuleRequiredOptions::class, 'missingKeysFor')) {
                return ModuleRequiredOptions::missingKeysFor(
                    (string) ($product->provisioning_module ?? ''),
                    $attachedKeys
                );
            }

            if (method_exists(ModuleRequiredOptions::class, 'missingKeys')) {
                return ModuleRequiredOptions::missingKeys($product);
            }
        }

        $module = strtolower(trim((string) ($product->provisioning_module ?? '')));

        // Inline map — keep in sync with ModuleRequiredOptions if that class is introduced.
        $requiredByModule = [
            'hyperv' => ['cpu', 'ram', 'disk'],
            'virtualizor' => ['cpu', 'ram', 'disk'],
            'proxmox' => ['cpu', 'ram', 'disk'],
            'cpanel' => ['plan'],
            'plesk' => ['plan'],
            'directadmin' => ['plan'],
        ];

        $required = $requiredByModule[$module] ?? [];

        if ($required === []) {
            return [];
        }

        $attachedSet = array_flip($attachedKeys);

        return array_values(array_filter($required, fn (string $key) => ! isset($attachedSet[$key])));
    }
}
