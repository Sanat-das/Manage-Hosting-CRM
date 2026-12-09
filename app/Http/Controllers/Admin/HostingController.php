<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\Integrations\Capabilities\HostingAccountInfoProvider;
use App\Contracts\Integrations\Capabilities\HostingAccountToolsProvider;
use App\Contracts\Integrations\ProvisioningResult;
use App\Exceptions\NoAvailableIpException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\HostingNote;
use App\Models\IpAddress;
use App\Models\IpSubnet;
use App\Models\Module;
use App\Models\Order;
use App\Models\PanelAccount;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProvisioningEvent;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\SslCertificate;
use App\Models\Vlan;
use App\Services\Billing\BillingService;
use App\Services\HostingService;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\IpAssignmentService;
use App\Services\Modules\ModuleManager;
use App\Services\Provisioning\ComputeDriver;
use App\Services\Provisioning\ComputeTemplateCatalog;
use App\Services\Provisioning\HypervTemplateCatalog;
use App\Services\Provisioning\ManualProvisioner;
use App\Services\Provisioning\PanelAccountActions;
use App\Services\Provisioning\ProvisioningDispatcher;
use App\Services\Provisioning\ProvisioningEventRecorder;
use App\Services\Provisioning\ServiceControlsDescriptor;
use App\Services\Provisioning\ServiceInstanceAdminService;
use App\Services\Provisioning\VmBuildDispatcher;
use App\Services\Provisioning\VmGuestCredentialStore;
use App\Services\Provisioning\VmOperationConflictException;
use App\Services\Provisioning\VmOperationDispatcher;
use App\Services\Provisioning\VmStatusPresenter;
use App\Support\Logging\AppLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Admin product/service account management (Session 3A.2).
 *
 * Ported from the reference Modules\Hosting\Presentation\HostingController
 * plus the local pilot (CustomerController) conventions:
 *   - create forces status 'pending' (reference CreateHostingCommand)
 *   - every write is audited (audit_log + customer activity_log)
 *   - status lifecycle actions (suspend/unsuspend/changePackage/destroy)
 *     delegate to HostingService so the guards stay in one place
 *
 * Permission gates: hosting.view (read), hosting.manage (write). The
 * reference granular hosting.create/edit/delete permissions do not exist in
 * the local seeder, so all write actions use hosting.manage.
 */
class HostingController extends Controller
{
    private const PER_PAGE = 20;

    /** Cap on the "choose specific IP" list so the edit page stays fast on large pools. */
    private const AVAILABLE_IP_LIMIT = 100;

    public function __construct(
        private readonly HostingService $hostingService,
        private readonly IpAssignmentService $ipAssignmentService,
        private readonly ManualProvisioner $manualProvisioner,
        private readonly ProvisioningEventRecorder $provisioningEvents,
        private readonly VmStatusPresenter $vmStatusPresenter,
        private readonly VmBuildDispatcher $vmBuildDispatcher,
        private readonly VmOperationDispatcher $vmOperationDispatcher,
        private readonly ServiceInstanceAdminService $serviceInstanceAdmin,
        private readonly ServiceControlsDescriptor $controls,
        private readonly PanelAccountActions $panelActions,
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search'));
        $status = $request->query('status');

        $accounts = HostingAccount::query()
            ->with(['customer.user:id,email,first_name,last_name', 'product:id,name,billing_cycle,price', 'product.group:id,name', 'product.pricing', 'product.moduleLinks', 'server:id,name,ip_address', 'ipAddresses:id,assigned_to_type,assigned_to_id,ip_address,type', 'order:id,next_billing_date,billing_cycle'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->orWhere('host_domain', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('customer.user', function ($u) use ($search) {
                            $u->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                });
            })
            ->when(in_array($status, HostingService::STATUSES, true), function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->when($status === 'awaiting_manual', function ($query) {
                $query->where('status', HostingService::STATUS_PENDING)
                    ->whereHas('product.moduleLinks', function ($q) {
                        $q->where('module_slug', 'hyperv')
                            ->where('enabled', true)
                            ->where('provisioning_mode', 'manual');
                    });
            })
            ->gridSort([
                'id' => 'id',
                'host_domain' => 'host_domain',
                'customer' => fn (Builder $q, string $dir) => $q->orderBy(Customer::select('company')->whereColumn('customers.id', 'hosting_accounts.customer_id'), $dir),
                'package' => 'product.name',
                'billing_cycle' => fn (Builder $q, string $dir) => $q->orderBy(Product::select('billing_cycle')->whereColumn('products.id', 'hosting_accounts.product_id'), $dir),
                'amount' => fn (Builder $q, string $dir) => $q->orderBy(Product::select('price')->whereColumn('products.id', 'hosting_accounts.product_id'), $dir),
                'due_date' => fn (Builder $q, string $dir) => $q->orderByRaw("COALESCE(next_due_date, (SELECT next_billing_date FROM orders WHERE orders.id = hosting_accounts.order_id)) {$dir}"),
                'created_at' => 'created_at',
                'status' => 'status',
            ])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $amounts = $accounts->mapWithKeys(fn ($a) => [$a->id => (float) $this->recurringAmountFor($a)])->all();

        $awaitingManualMap = $accounts->getCollection()->mapWithKeys(function ($account) {
            $isAwaiting = $account->status === HostingService::STATUS_PENDING
                && $account->product?->moduleLinks?->contains(fn ($link) => $link->module_slug === 'hyperv' && (bool) $link->enabled && $link->provisioning_mode === 'manual') === true;

            return [$account->id => $isAwaiting];
        })->all();

        return view('admin.hosting.index', compact('accounts', 'search', 'status', 'amounts', 'awaitingManualMap'));
    }

    public function create(): View
    {
        return view('admin.hosting.create', $this->formOptions());
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->has('host_domain')) {
            $request->merge(['host_domain' => trim((string) $request->input('host_domain', ''))]);
        }

        $validated = $request->validate($this->rules());

        try {
            $account = DB::transaction(function () use ($validated, $request) {
                // username/prefix are legacy/module-managed — auto-fill if missing for backward compat
                $username = $validated['username'] ?? null;
                if ($username === null || trim($username) === '') {
                    $username = null;
                }
                $account = HostingAccount::create([
                    'customer_id' => $validated['customer_id'],
                    'product_id' => $validated['product_id'],
                    'server_id' => $validated['server_id'] ?? null,
                    'username' => $username,
                    'host_domain' => $validated['host_domain'] ?? null,
                    'username_prefix' => $validated['username_prefix'] ?? null,
                    'status' => HostingService::STATUS_PENDING,
                ]);

                $this->hostingService->audit(
                    $account,
                    'hosting.created',
                    "Product/Service #{$account->id} created",
                    ['by' => $request->user()->email],
                );

                return $account;
            });
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['error' => 'Could not create product/service: '.$e->getMessage()]);
        }

        return redirect()
            ->route('admin.hosting.show', $account)
            ->with('success', "Product/Service #{$account->id} created (status: pending).");
    }

    public function show(HostingAccount $hostingAccount): View
    {
        $hostingAccount->load([
            'customer.user',
            'product', 'product.moduleLinks',
            'server',
            'order', 'order.domain', 'order.invoices', 'order.items',
        ]);

        // Read-only resolver: the Service Instances page is gone, so a GET must
        // never create a ServiceInstance row here (serviceForHosting() would).
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        // Eligible move targets for the Service lifecycle card. Shared with
        // edit() so both surfaces offer the same choices; the shared service
        // still re-checks every guard on submit.
        $moveTargets = $this->moveTargetsFor($serviceInstance);

        $audit = AuditLog::query()
            ->where('entity_type', 'hosting_account')
            ->where('entity_id', $hostingAccount->id)
            ->with('user:id,first_name,last_name,email')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $packages = Product::query()
            ->where('status', 'active')
            ->whereHas('group', fn ($q) => $q->where('is_hosting', true))
            ->orderBy('name')
            ->get(['id', 'name', 'price', 'billing_cycle']);

        // IP lease state for the Info tab: the lease lives on the polymorphic
        // ip_addresses pair, not on hosting_accounts itself. An account can
        // hold several leases (e.g. public + private), so list them all
        // rather than a single first lease. Pool browsing / editing moved to
        // the edit page (see edit()).
        $assignedIps = IpAddress::query()
            ->where('assigned_to_type', HostingAccount::class)
            ->where('assigned_to_id', $hostingAccount->id)
            ->with(['subnet.vlan', 'subnet.datacenter'])
            ->orderBy('id')
            ->get();

        // Verify display: eager-load status is derived from assigned_to_type vs type, so
        // assigned rows will show "Assigned" regardless of the underlying `type` column
        // (legacy rows may have type=Available while still leased).

        // SSL monitoring (WHMCS-style): certificates for the linked order,
        // plus any for this account matching the account's primary domain.
        $sslCerts = collect();

        if ($hostingAccount->order_id !== null) {
            $sslCerts = $sslCerts->concat(
                SslCertificate::query()->where('order_id', $hostingAccount->order_id)->get()
            );
        }

        if ($hostingAccount->host_domain) {
            $sslCerts = $sslCerts->concat(
                SslCertificate::query()
                    ->where('customer_id', $hostingAccount->customer_id)
                    ->where('domain_name', $hostingAccount->host_domain)
                    ->get()
            );
        }

        $sslCerts = $sslCerts->unique('id')->values()->sortByDesc('expiry_date');

        // Billing context for the Billing tab: recurring amount resolved from
        // the order's cycle when one exists (see recurringAmountFor), plus the
        // linked order and its invoices for the invoice list.
        $order = $hostingAccount->order;
        $recurringAmount = $this->recurringAmountFor($hostingAccount);

        // Package resources snapshot captured at order time: the config_options
        // JSON on the order item matching this account's product. Null when the
        // account has no order / no matching item / no snapshot — the view then
        // falls back to the live product option links.
        // Add-on lines carry the parent service's product_id, so only the
        // service line itself may answer for this account's product.
        $packageSnapshot = $hostingAccount->order?->items
            ->first(fn ($item) => $item->product_addon_id === null && (int) $item->product_id === (int) $hostingAccount->product_id)
            ?->config_options
            ?? null;

        // Module data for the Info tab: every active module plus this account's
        // product pivot rows (enabled flag + per-product config). The view
        // renders it read-only — enabling/configuring happens on the product
        // show/edit pages.
        $modules = app(ModuleManager::class)->active();

        // Module capability contributions for this account's product: every
        // active module implementing HostingAccountInfoProvider contributes a
        // read-only panel and every one implementing HostingAccountToolsProvider
        // contributes its own tools section (buttons + modals + JS). The pivot
        // config is decrypted before it reaches the module; the module decides
        // what (if anything) to render for this account.
        $modulePanels = [];
        $moduleTools = [];
        $manager = app(ModuleManager::class);
        $registry = app(IntegrationRegistry::class);

        foreach ($modules as $module) {
            $instance = $manager->resolve($module);

            if (! $instance instanceof HostingAccountInfoProvider
                && ! $instance instanceof HostingAccountToolsProvider) {
                continue;
            }

            $link = $hostingAccount->product?->moduleLinks->firstWhere('module_slug', $module->slug);

            if ($link === null || ! $link->enabled) {
                continue;
            }

            $config = $manager->decryptConfig($module, $link->config ?? []);

            if ($instance instanceof HostingAccountInfoProvider) {
                $panel = $instance->hostingAccountInfo($hostingAccount, $config);

                if ($panel !== null) {
                    $modulePanels[] = $panel;
                }
            }

            if ($instance instanceof HostingAccountToolsProvider) {
                $tools = $instance->hostingAccountTools($hostingAccount, $config);

                if ($tools !== null) {
                    $moduleTools[] = $tools;
                }
            }
        }

        // Notes for the Notes tab: super-user (hosting.manage) can add/edit/delete.
        $notes = HostingNote::query()
            ->where('hosting_account_id', $hostingAccount->id)
            ->with('user:id,first_name,last_name,email')
            ->orderByDesc('is_important')
            ->orderByDesc('created_at')
            ->get();

        // Hyper-V effective templates for the admin Create modal (per-product restriction)
        $hypervEffectiveOptions = [];
        $hypervEffectiveDefault = null;
        $hypervCuratedCount = 0;
        if ($hostingAccount->server && method_exists($hostingAccount->server, 'hypervTemplateVms')) {
            $hypervCuratedCount = count($hostingAccount->server->hypervTemplateVms());
            $productAllowed = [];
            try {
                $hypervLinkForEffective = $hostingAccount->product?->moduleLinks?->firstWhere('module_slug', 'hyperv')
                    ?? ($hostingAccount->product ? $hostingAccount->product->moduleLinks()->where('module_slug', 'hyperv')->first() : null);
                if ($hypervLinkForEffective) {
                    $rawCfg = is_array($hypervLinkForEffective->config) ? $hypervLinkForEffective->config : [];
                    $dec = app(IntegrationRegistry::class)->decryptConfigFor('hyperv', $rawCfg);
                    $rawAllowed = $dec['allowed_templates'] ?? [];
                    $productAllowed = HypervTemplateCatalog::sanitizeAllowed(is_array($rawAllowed) ? $rawAllowed : []);
                }
            } catch (\Throwable) {
                $productAllowed = [];
            }
            $hypervEffectiveOptions = HypervTemplateCatalog::effectiveOptions($hostingAccount->server, $productAllowed);
            $def = $hostingAccount->server->hypervDefaultTemplate();
            if ($def !== null && $def !== '' && in_array($def, array_column($hypervEffectiveOptions, 'name'), true)) {
                $hypervEffectiveDefault = $def;
            } elseif ($def !== null && $def !== '' && $productAllowed !== [] && ! in_array($def, array_column($hypervEffectiveOptions, 'name'), true)) {
                $hypervEffectiveDefault = null;
            } else {
                $hypervEffectiveDefault = $def;
                if ($hypervEffectiveDefault !== null && ! in_array($hypervEffectiveDefault, array_column($hypervEffectiveOptions, 'name'), true)) {
                    $hypervEffectiveDefault = $hypervEffectiveOptions[0]['name'] ?? null;
                }
            }
            // If effective empty but curated non-empty, keep default null so view shows empty-state
            if ($hypervEffectiveOptions === [] && $hypervCuratedCount > 0) {
                $hypervEffectiveDefault = null;
            }
        }

        $vmStatus = $this->vmStatusPresenter->build($hostingAccount);
        // Credential hint for the UI (never the password itself): the status
        // presenter already resolved the stored guest credentials.
        $vmGuestUsername = $vmStatus['credentials']['username'] ?? 'Administrator';
        $vmHasStoredPassword = (bool) ($vmStatus['credentials']['stored'] ?? false);

        return view('admin.hosting.show', [
            'hostingAccount' => $hostingAccount,
            'serviceInstance' => $serviceInstance,
            'moveTargets' => $moveTargets,
            'modules' => $modules,
            'modulePanels' => $modulePanels,
            'moduleTools' => $moduleTools,
            'audit' => $audit,
            'packages' => $packages,
            'assignedIps' => $assignedIps,
            'sslCerts' => $sslCerts,
            'recurringAmount' => $recurringAmount,
            'order' => $order,
            'domain' => $order?->domain,
            'invoices' => $order?->invoices ?? collect(),
            'packageSnapshot' => $packageSnapshot,
            'notes' => $notes,
            'hypervEffectiveOptions' => $hypervEffectiveOptions,
            'hypervEffectiveDefault' => $hypervEffectiveDefault,
            'hypervCuratedCount' => $hypervCuratedCount,
            'latestProvisioningEvent' => ProvisioningEvent::where('hosting_account_id', $hostingAccount->id)->orderByDesc('id')->first(),
            'vmStatus' => $vmStatus,
            'vmGuestUsername' => $vmGuestUsername,
            'vmHasStoredPassword' => $vmHasStoredPassword,
        ]);
    }

    /**
     * Notes tab: super-users (hosting.manage) can add internal notes about the product/service.
     */
    public function storeNote(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:5000'],
            'is_important' => ['sometimes', 'boolean'],
        ]);

        $note = HostingNote::create([
            'hosting_account_id' => $hostingAccount->id,
            'user_id' => $request->user()->id,
            'note' => $validated['note'],
            'is_important' => $request->boolean('is_important'),
        ]);

        $this->hostingService->audit($hostingAccount, 'hosting.note_added', "Note #{$note->id} added to #{$hostingAccount->id}", ['by' => $request->user()->email, 'note_id' => $note->id]);

        return redirect()->route('admin.hosting.show', ['hostingAccount' => $hostingAccount, 'tab' => 'notes'])->with('success', 'Note added.');
    }

    public function updateNote(Request $request, HostingAccount $hostingAccount, HostingNote $note): RedirectResponse
    {
        abort_unless($note->hosting_account_id === $hostingAccount->id, 404);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:5000'],
            'is_important' => ['sometimes', 'boolean'],
        ]);

        $note->update([
            'note' => $validated['note'],
            'is_important' => $request->boolean('is_important'),
        ]);

        $this->hostingService->audit($hostingAccount, 'hosting.note_updated', "Note #{$note->id} updated on #{$hostingAccount->id}", ['by' => $request->user()->email, 'note_id' => $note->id]);

        return redirect()->route('admin.hosting.show', ['hostingAccount' => $hostingAccount, 'tab' => 'notes'])->with('success', 'Note updated.');
    }

    public function destroyNote(Request $request, HostingAccount $hostingAccount, HostingNote $note): RedirectResponse
    {
        abort_unless($note->hosting_account_id === $hostingAccount->id, 404);

        $note->delete();

        $this->hostingService->audit($hostingAccount, 'hosting.note_deleted', "Note #{$note->id} deleted from #{$hostingAccount->id}", ['by' => $request->user()->email, 'note_id' => $note->id]);

        return redirect()->route('admin.hosting.show', ['hostingAccount' => $hostingAccount, 'tab' => 'notes'])->with('success', 'Note deleted.');
    }

    public function edit(HostingAccount $hostingAccount): View
    {
        $options = $this->formOptions();

        // Ensure the currently assigned server is always selectable, even if it
        // has since been marked inactive.
        if ($hostingAccount->server_id !== null && $options['servers']->doesntContain('id', $hostingAccount->server_id)) {
            $options['servers'] = $options['servers']
                ->push(Server::find($hostingAccount->server_id))
                ->filter()
                ->sortBy('name')
                ->values();
        }

        // Same for the product: the select lists hosting-group products only,
        // so an account on any other product would render with a different
        // option selected and silently reassign on save.
        if ($hostingAccount->product_id !== null && $options['products']->doesntContain('id', $hostingAccount->product_id)) {
            $options['products'] = $options['products']
                ->push(Product::find($hostingAccount->product_id))
                ->filter()
                ->sortBy('name')
                ->values();
        }

        // IP lease state for the IP management card on the edit page: the
        // leases currently held by this account, plus the unassigned pool the
        // admin can pull from / pick from.
        $assignedIps = IpAddress::query()
            ->where('assigned_to_type', HostingAccount::class)
            ->where('assigned_to_id', $hostingAccount->id)
            ->with(['subnet.vlan', 'subnet.datacenter'])
            ->orderBy('id')
            ->get();

        $availableIps = IpAddress::query()
            ->whereNull('assigned_to_type')
            ->with(['subnet.vlan'])
            ->orderBy('id')
            ->limit(self::AVAILABLE_IP_LIMIT)
            ->get(['id', 'subnet_id', 'ip_address', 'ip_version', 'type']);

        $ipSubnets = IpSubnet::orderBy('subnet_cidr')->get(['id', 'name', 'subnet_cidr']);

        $vlans = Vlan::orderBy('vlan_id')
            ->get(['id', 'name', 'vlan_id'])
            ->map(fn ($v): array => [
                'value' => $v->id,
                'label' => ($v->name ?: 'VLAN '.$v->vlan_id).' ('.$v->vlan_id.')',
            ])
            ->all();

        // Billing context for the Billing tab: the linked order (cycle,
        // dates, payment method, subscription id) plus the recurring amount
        // resolution used on the show page — the form pre-fills from these.
        $order = $hostingAccount->order;

        // Shared with the order create form so both surfaces offer the same
        // methods. The stored value stays selectable even when it is not in
        // the list, so an unrelated save never silently rewrites it.
        $paymentMethods = Order::PAYMENT_METHODS;
        $currentPaymentMethod = $order?->payment_method;
        if ($currentPaymentMethod !== null && $currentPaymentMethod !== '' && ! array_key_exists($currentPaymentMethod, $paymentMethods)) {
            $paymentMethods[$currentPaymentMethod] = ucfirst(str_replace('_', ' ', $currentPaymentMethod));
        }

        $recurringAmount = $this->recurringAmountFor($hostingAccount);

        // Service lifecycle card on the Lifecycle tab: the same read-only
        // resolver and move targets the show page used before the card moved.
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);
        $moveTargets = $this->moveTargetsFor($serviceInstance);
        $controls = $this->controls->describe($hostingAccount, $serviceInstance);

        return view('admin.hosting.edit', $options + [
            'hostingAccount' => $hostingAccount,
            'serviceInstance' => $serviceInstance,
            'moveTargets' => $moveTargets,
            'controls' => $controls,
            'assignedIps' => $assignedIps,
            'availableIps' => $availableIps,
            'ipSubnets' => $ipSubnets,
            'vlans' => $vlans,
            'packages' => $options['products'],
            'order' => $order,
            'paymentMethods' => $paymentMethods,
            'billingItem' => $order?->items()->whereNull('product_addon_id')->where('product_id', $hostingAccount->product_id)->first()
                ?? $order?->items()->whereNull('product_addon_id')->orderBy('id')->first(),
            'recurringAmount' => $recurringAmount,
        ]);
    }

    public function update(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        if ($request->has('host_domain')) {
            $request->merge(['host_domain' => trim((string) $request->input('host_domain', ''))]);
        }

        $validated = $request->validate(
            $this->rules()
            + ['status' => ['sometimes', Rule::in(HostingService::STATUSES)]]
        );

        $originalHostDomain = $hostingAccount->getRawOriginal('host_domain') ?? $hostingAccount->getOriginal('host_domain');

        try {
            DB::transaction(function () use ($hostingAccount, $validated, $request) {
                $hostingAccount->update($validated);

                $this->hostingService->audit(
                    $hostingAccount,
                    'hosting.updated',
                    "Product/Service #{$hostingAccount->id} updated",
                    ['by' => $request->user()->email],
                );
            });
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['error' => 'Could not update product/service: '.$e->getMessage()]);
        }

        $redirect = redirect()->route('admin.hosting.show', $hostingAccount);

        $renameOutcome = $this->syncModuleRenameOnHostDomainChange($hostingAccount, $originalHostDomain);

        if ($renameOutcome === null) {
            return $redirect->with('success', "Product/Service #{$hostingAccount->id} updated.");
        }

        if ($renameOutcome['success']) {
            return $redirect->with(
                'success',
                "Product/Service #{$hostingAccount->id} updated. {$renameOutcome['message']}"
            );
        }

        // The account keeps the new host_domain (the VM GUID linkage makes that
        // safe) — the failed rename is surfaced loudly next to the success.
        return $redirect
            ->with('success', "Product/Service #{$hostingAccount->id} updated.")
            ->with('error', 'VM rename failed: '.$renameOutcome['message']);
    }

    /**
     * Display labels for the rename flash/event messages. Registry names
     * (e.g. "Hyper-V Compute") are product names, not the "X VM renamed"
     * phrasing the rename flow has always used.
     *
     * @var array<string, string>
     */
    private const RENAME_MODULE_LABELS = [
        'hyperv' => 'Hyper-V',
        'proxmox' => 'Proxmox VE',
    ];

    /**
     * Rename the VM on the host after the admin changed the hosting
     * account's host_domain — for every enabled product-module link whose
     * driver exposes rename().
     *
     * Returns null when there is nothing to do (name unchanged, no enabled
     * link with rename support, or no mirrored ServiceInstance/PanelAccount —
     * a host_domain change on a non-provisioned service still saves cleanly).
     * Otherwise returns ['success' => bool, 'old'/'new'/'message'] and records
     * one `update` provisioning event (action=rename) per renamed module.
     *
     * @return array{success:bool,old:string,new:string,message:string}|null
     */
    private function syncModuleRenameOnHostDomainChange(HostingAccount $hostingAccount, mixed $originalHostDomain): ?array
    {
        $old = trim((string) ($originalHostDomain ?? ''));
        $newRaw = $hostingAccount->getAttributes()['host_domain'] ?? null;
        $new = trim((string) ($newRaw ?? ''));

        if ($old === '' || $new === '' || $old === $new) {
            return null;
        }

        $links = ProductModule::where('product_id', $hostingAccount->product_id)
            ->where('enabled', true)
            ->get();

        if ($links->isEmpty()) {
            return null;
        }

        // Mirrored service only — never create one here.
        $service = null;
        if ($hostingAccount->order_id !== null) {
            $service = ServiceInstance::where('order_id', $hostingAccount->order_id)->first();
        }
        if ($service === null) {
            $service = ServiceInstance::where('service_tag', 'HOST-'.$hostingAccount->id)->first();
        }

        if ($service === null) {
            return null;
        }

        $attempts = 0;
        $renamed = [];
        $failures = [];

        foreach ($links as $link) {
            $slug = strtolower(trim((string) ($link->module_slug ?? '')));

            if ($slug === '') {
                continue;
            }

            $driver = $this->renameDriverFor($slug);

            if ($driver === null) {
                continue;
            }

            $panelAccount = PanelAccount::where('service_instance_id', $service->id)
                ->where('panel', $slug)
                ->first();

            if ($panelAccount === null) {
                continue;
            }

            $label = self::RENAME_MODULE_LABELS[$slug] ?? app(IntegrationRegistry::class)->nameFor($slug);
            $attempts++;

            $payload = [
                'module' => $slug,
                'action' => 'rename',
                'hosting_account_id' => $hostingAccount->id,
                'order_id' => $hostingAccount->order_id,
                'order_number' => $hostingAccount->order?->order_number,
                'old_name' => $old,
                'new_name' => $new,
            ];

            try {
                $event = $this->provisioningEvents->begin('update', $payload, $service->id, $hostingAccount->id);
            } catch (\Throwable $e) {
                AppLog::provisioning()->error('Module rename event could not be opened', [
                    'hosting_account_id' => $hostingAccount->id,
                    'module' => $slug,
                    'error' => $e->getMessage(),
                ]);

                $failures[] = ['label' => $label, 'message' => $e->getMessage()];

                continue;
            }

            try {
                $result = $driver->rename($service, $new);
            } catch (\Throwable $e) {
                AppLog::provisioning()->error('Module rename threw', [
                    'hosting_account_id' => $hostingAccount->id,
                    'module' => $slug,
                    'old_name' => $old,
                    'new_name' => $new,
                    'error' => $e->getMessage(),
                ]);
                $this->provisioningEvents->fail($event, $e->getMessage());

                $failures[] = ['label' => $label, 'message' => $e->getMessage()];

                continue;
            }

            if (! $result->success) {
                $message = $result->message ?? 'VM rename failed.';
                $this->provisioningEvents->fail($event, $message);

                $failures[] = ['label' => $label, 'message' => $message];

                continue;
            }

            $this->provisioningEvents->complete(
                $event,
                $result->message ?? "{$label} VM renamed to '{$new}'",
                is_array($result->data ?? null) ? $result->data : []
            );

            $renamed[] = $label;
        }

        if ($attempts === 0) {
            return null;
        }

        if ($failures === []) {
            $messages = array_map(static fn (string $label): string => "{$label} VM renamed from '{$old}' to '{$new}'.", $renamed);

            return ['success' => true, 'old' => $old, 'new' => $new, 'message' => implode(' ', $messages)];
        }

        // A single attempted module keeps the historical bare message so the
        // Hyper-V-only flow reads exactly as before; several modules name
        // which one failed.
        if ($attempts === 1) {
            return ['success' => false, 'old' => $old, 'new' => $new, 'message' => (string) $failures[0]['message']];
        }

        $messages = array_map(static fn (array $failure): string => "{$failure['label']}: {$failure['message']}", $failures);

        return ['success' => false, 'old' => $old, 'new' => $new, 'message' => implode('; ', $messages)];
    }

    /**
     * Resolve the driver for a module slug when it exposes rename(), else
     * null (skip silently). Mirrors the moduleAction() resolution order
     * (registry first, ModuleManager fallback).
     */
    private function renameDriverFor(string $slug): ?object
    {
        try {
            $registry = app(IntegrationRegistry::class);

            if ($registry->has($slug)) {
                $candidate = $registry->instanceFor($slug);

                return $candidate !== null && method_exists($candidate, 'rename') ? $candidate : null;
            }

            $module = app(ModuleManager::class)->find($slug);

            if ($module === null || $module->status !== Module::STATUS_ACTIVE) {
                return null;
            }

            $driver = app(ModuleManager::class)->capabilityInstance($module, 'provisioning');

            return $driver !== null && method_exists($driver, 'rename') ? $driver : null;
        } catch (\Throwable $e) {
            AppLog::provisioning()->error('Module rename driver resolution failed', ['module' => $slug, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Delete = reference soft delete: terminate the account (status ->
     * terminated) rather than hard-removing the row, preserving the audit
     * trail and any linked billing history.
     */
    public function destroy(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        try {
            $this->hostingService->terminate($hostingAccount, $request->input('reason'));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $reason = trim((string) ($request->input('reason') ?? ''));

        if ($moduleError = $this->syncModuleOnHostingChange($hostingAccount, 'terminate', $request->user()?->id, $reason !== '' ? ['reason' => $reason] : [])) {
            return redirect()
                ->route('admin.hosting.index')
                ->with('success', "Product/Service #{$hostingAccount->id} terminated locally.")
                ->with('error', $moduleError);
        }

        return redirect()
            ->route('admin.hosting.index')
            ->with('success', "Product/Service #{$hostingAccount->id} terminated (remote sync queued).");
    }

    /**
     * Best-effort remote sync for the local hosting lifecycle: queues one
     * operation per enabled provisioning module link that supports the verb
     * (each link's own slug is passed explicitly so multi-module accounts
     * sync every module). Returns null when everything queued (or no module
     * applies), otherwise a human-readable error for the flash message.
     * Never throws.
     *
     * The local status flip stays synchronous in the caller; a remote
     * failure now surfaces as a failed provisioning event instead of an
     * error flash, so callers word the success flash as queued. A
     * queue-time refusal (conflict, unresolvable module) still returns here
     * for the error flash.
     */
    private function syncModuleOnHostingChange(HostingAccount $hostingAccount, string $verb, ?int $actorId = null, array $options = []): ?string
    {
        try {
            $registry = app(IntegrationRegistry::class);
            $links = $hostingAccount->product?->moduleLinks()->where('enabled', true)->get() ?? collect();
            $errors = [];

            foreach ($links as $link) {
                $slug = strtolower(trim((string) ($link->module_slug ?? '')));
                if ($slug === '') {
                    continue;
                }

                $driver = ComputeDriver::resolve($slug);

                if ($driver === null || ! method_exists($driver, $verb)) {
                    continue;
                }

                try {
                    $this->vmOperationDispatcher->dispatch($hostingAccount, $verb, $options, $actorId, $slug);
                } catch (\Throwable $e) {
                    AppLog::provisioning()->warning('Hosting lifecycle module sync could not be queued', [
                        'hosting_account_id' => $hostingAccount->id,
                        'module' => $slug,
                        'action' => $verb,
                        'error' => $e->getMessage(),
                    ]);
                    $errors[] = "{$registry->nameFor($slug)}: {$e->getMessage()}";
                }

                // The host may have changed state even when the call failed;
                // never let the next render replay the pre-action probe.
                $this->vmStatusPresenter->forgetVmState($slug, $hostingAccount->id);
            }

            if ($errors !== []) {
                return 'Remote sync could not be queued — '.implode('; ', $errors);
            }

            return null;
        } catch (\Throwable $e) {
            AppLog::provisioning()->error('Hosting lifecycle module sync failed', [
                'hosting_account_id' => $hostingAccount->id,
                'action' => $verb,
                'error' => $e->getMessage(),
            ]);

            return "Remote sync could not run: {$e->getMessage()}";
        }
    }

    /**
     * Eligible move targets for the Service lifecycle card. Read-only: the
     * view never queries, and an impossible move is not offered. The shared
     * service still re-checks every guard on submit.
     */
    private function moveTargetsFor(?ServiceInstance $serviceInstance): Collection
    {
        if ($serviceInstance === null) {
            return collect();
        }

        $method = strtolower(trim((string) $serviceInstance->provisioning_method));

        return Server::query()
            ->where('status', 'active')
            ->where('id', '!=', (int) $serviceInstance->server_id)
            ->when(
                in_array($method, app(IntegrationRegistry::class)->serverTypeSlugs(), true),
                fn ($query) => $query->where('server_type', $method),
            )
            ->orderBy('name')
            ->get(['id', 'name', 'server_type']);
    }

    /**
     * Resolve the ServiceInstance mirrored by this hosting account without
     * ever creating one. Order id first, then the HOST-<id> service tag — the
     * same read-only lookup ManualProvisioner::findExistingService() uses.
     */
    private function resolveServiceInstance(HostingAccount $hostingAccount): ?ServiceInstance
    {
        $serviceInstance = null;

        if ($hostingAccount->order_id !== null) {
            $serviceInstance = ServiceInstance::where('order_id', $hostingAccount->order_id)->first();
        }

        if ($serviceInstance === null) {
            $serviceInstance = ServiceInstance::where('service_tag', 'HOST-'.$hostingAccount->id)->first();
        }

        return $serviceInstance;
    }

    private function serviceLifecycleUrl(HostingAccount $hostingAccount): string
    {
        return route('admin.hosting.edit', $hostingAccount).'?'.http_build_query(['tab' => 'lifecycle']);
    }

    /**
     * Map the shared service's descriptor onto a flash + redirect. Every
     * outcome lands back on the Lifecycle tab that owns these actions.
     *
     * @param  array{success: bool, message: string, redirect: string}  $outcome
     */
    private function serviceOutcomeRedirect(HostingAccount $hostingAccount, array $outcome): RedirectResponse
    {
        return redirect()
            ->to($this->serviceLifecycleUrl($hostingAccount))
            ->with($outcome['success'] ? 'success' : 'error', $outcome['message']);
    }

    public function updateServiceStatus(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        if ($serviceInstance === null) {
            return redirect()
                ->to($this->serviceLifecycleUrl($hostingAccount))
                ->with('error', 'No linked Service Instance was found for this hosting account.');
        }

        $validated = $request->validate(ServiceInstanceAdminService::updateRules());
        $this->serviceInstanceAdmin->updateStatus($serviceInstance, $validated);

        return redirect()
            ->to($this->serviceLifecycleUrl($hostingAccount))
            ->with('success', 'Service status updated.');
    }

    public function moveServer(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        if ($serviceInstance === null) {
            return redirect()
                ->to($this->serviceLifecycleUrl($hostingAccount))
                ->with('error', 'No linked Service Instance was found for this hosting account.');
        }

        $validated = $request->validate(ServiceInstanceAdminService::moveRules());

        return $this->serviceOutcomeRedirect($hostingAccount, $this->serviceInstanceAdmin->move(
            $serviceInstance,
            (int) $validated['server_id'],
            (bool) ($validated['confirm_machine_handled'] ?? false),
        ));
    }

    public function provisionService(HostingAccount $hostingAccount): RedirectResponse
    {
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        if ($serviceInstance === null) {
            return redirect()
                ->to($this->serviceLifecycleUrl($hostingAccount))
                ->with('error', 'No linked Service Instance was found for this hosting account.');
        }

        return $this->serviceOutcomeRedirect(
            $hostingAccount,
            $this->serviceInstanceAdmin->provision($serviceInstance),
        );
    }

    public function terminateService(HostingAccount $hostingAccount): RedirectResponse
    {
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        if ($serviceInstance === null) {
            return redirect()
                ->to($this->serviceLifecycleUrl($hostingAccount))
                ->with('error', 'No linked Service Instance was found for this hosting account.');
        }

        return $this->serviceOutcomeRedirect(
            $hostingAccount,
            $this->serviceInstanceAdmin->terminate($serviceInstance),
        );
    }

    public function serviceSuspend(HostingAccount $hostingAccount): RedirectResponse
    {
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        if ($serviceInstance === null) {
            return redirect()
                ->to($this->serviceLifecycleUrl($hostingAccount))
                ->with('error', 'No linked Service Instance was found for this hosting account.');
        }

        return $this->serviceOutcomeRedirect(
            $hostingAccount,
            $this->serviceInstanceAdmin->suspend($serviceInstance),
        );
    }

    public function serviceUnsuspend(HostingAccount $hostingAccount): RedirectResponse
    {
        $serviceInstance = $this->resolveServiceInstance($hostingAccount);

        if ($serviceInstance === null) {
            return redirect()
                ->to($this->serviceLifecycleUrl($hostingAccount))
                ->with('error', 'No linked Service Instance was found for this hosting account.');
        }

        return $this->serviceOutcomeRedirect(
            $hostingAccount,
            $this->serviceInstanceAdmin->unsuspend($serviceInstance),
        );
    }

    public function suspend(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $this->hostingService->suspend($hostingAccount, $validated['reason'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        // Queued remote sync: the local suspend is committed; a queue-time
        // refusal is surfaced, not rolled back (same contract as
        // OrderService::applyLifecycleEffects). A remote failure lands on the
        // queued event instead.
        $reason = trim((string) ($validated['reason'] ?? ''));

        if ($moduleError = $this->syncModuleOnHostingChange($hostingAccount, 'suspend', $request->user()?->id, $reason !== '' ? ['reason' => $reason] : [])) {
            return back()
                ->with('success', "Product/Service #{$hostingAccount->id} suspended locally.")
                ->with('error', $moduleError);
        }

        return back()->with('success', "Product/Service #{$hostingAccount->id} suspended (remote sync queued).");
    }

    public function unsuspend(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        try {
            $this->hostingService->unsuspend($hostingAccount);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($moduleError = $this->syncModuleOnHostingChange($hostingAccount, 'unsuspend', $request->user()?->id)) {
            return back()
                ->with('success', "Product/Service #{$hostingAccount->id} reactivated locally.")
                ->with('error', $moduleError);
        }

        return back()->with('success', "Product/Service #{$hostingAccount->id} reactivated (remote sync queued).");
    }

    /**
     * Reopen a terminated service for re-provisioning.
     */
    public function restore(HostingAccount $hostingAccount): RedirectResponse
    {
        try {
            $this->hostingService->restore($hostingAccount);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Product/Service #{$hostingAccount->id} restored to pending. Re-provision it from the Service console.");
    }

    /**
     * Direct module action on a hosting account (Hyper-V: Create / Start /
     * Stop / Restart / Delete; other modules: legacy Create / Suspend /
     * Unsuspend / Terminate / Delete).
     *
     * Direct means the enabled module instance is called straight from the
     * hosting account — NOT via the order ProvisioningDispatcher. The target
     * ServiceInstance is the hosting account's order service when one exists,
     * otherwise a minimal instance mirrored from the hosting row (same
     * server/domain/identity) so compute modules have a server to talk to.
     * Local hosting status follows only when the module reports success, and
     * every outcome is audited.
     *
     * Production guards: Restart and Delete require typing the account's
     * host_domain (typed confirmation, not a single click); Delete refuses a
     * Running VM (stop first — never stop-and-delete in one click); the
     * power actions are state-checked on the host (no blind -Force).
     */
    public function moduleAction(Request $request, HostingAccount $hostingAccount): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'module_slug' => ['required', 'string', 'max:100'],
            'action' => ['required', 'string', 'in:create,start,stop,restart,delete,suspend,unsuspend,terminate,reset_password'],
            'confirm' => ['nullable', 'string', 'max:255'],
            'delete_vhd' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'new_password' => ['nullable', 'string', 'max:128'],
            'username' => ['nullable', 'string', 'max:64'],
            'current_password' => ['nullable', 'string', 'max:128'],
            // `template` is the generalized field; `template_vm` stays accepted
            // for back-compat with the Hyper-V partial and older clients.
            'template' => ['nullable', 'string', 'max:64'],
            'template_vm' => ['nullable', 'string', 'max:64'],
            'start_after_create' => ['nullable', 'boolean'],
            'guest_username' => ['nullable', 'string', 'max:64'],
            // The opt-in rotation must authenticate inside the guest with the
            // template's CURRENT password before it can set a new one.
            'guest_password' => ['nullable', 'string', 'max:128', Rule::requiredIf(fn () => $request->boolean('apply_password'))],
            'apply_password' => ['nullable', 'boolean'],
        ], [
            'guest_password.required' => "Enter the template's current Administrator password so the panel can set a new one.",
        ]);

        $slug = trim((string) $validated['module_slug']);
        $registry = app(IntegrationRegistry::class);
        $manager = app(ModuleManager::class);

        // Compute create → async queued job (host-verified). Any module with
        // selectable templates (Hyper-V, Proxmox VE) builds through the same
        // durable-event pipeline; the template value is validated against the
        // product's effective set inside ManualProvisioner before the host is
        // touched.
        if ($validated['action'] === 'create' && ComputeTemplateCatalog::supports($slug)) {
            $rawTemplate = $validated['template'] ?? $validated['template_vm'] ?? null;
            $template = $rawTemplate !== null ? trim((string) $rawTemplate) : '';
            $template = $template !== '' ? $template : null;
            $guestUsername = isset($validated['guest_username']) ? trim((string) $validated['guest_username']) : null;
            if ($guestUsername === '') {
                $guestUsername = null;
            }
            $guestPassword = isset($validated['guest_password']) ? trim((string) $validated['guest_password']) : null;
            if ($guestPassword === '') {
                $guestPassword = null;
            }
            $startAfterCreate = (bool) $request->boolean('start_after_create');

            // Guard: a build already queued/running for this account (shared
            // with the client portal through the dispatcher service).
            if ($this->vmBuildDispatcher->isBuildRunning($hostingAccount)) {
                $msg = 'A VM build is already running for this service.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['ok' => false, 'message' => $msg], 409);
                }

                return back()->with('error', $msg);
            }

            try {
                $event = $this->vmBuildDispatcher->dispatch(
                    $hostingAccount,
                    $template,
                    $startAfterCreate,
                    $guestUsername,
                    $guestPassword,
                    (bool) $request->boolean('apply_password'),
                    $slug,
                );

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['ok' => true, 'started' => true, 'event_id' => $event->id, 'action' => 'create', 'message' => 'VM build started.'], 202);
                }

                return back()->with('info', 'VM build started.');
            } catch (\Throwable $e) {
                AppLog::provisioning()->error('Queued VM create failed', [
                    'hosting_account_id' => $hostingAccount->id,
                    'module' => $slug,
                    'error' => $e->getMessage(),
                ]);
                $msg = $e->getMessage();
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['ok' => false, 'message' => $msg], 422);
                }

                return back()->with('error', $msg);
            }
        }

        // Every non-create verb runs queued through the durable-event
        // pipeline (RunVmOperation); only non-compute create stays inline
        // below. Guards keep their exact messages and status codes.
        if ($validated['action'] !== 'create') {
            return $this->queueVmOperation($request, $hostingAccount, $validated, $slug);
        }

        $driver = null;
        $displayName = $registry->nameFor($slug);
        $link = $hostingAccount->product?->moduleLinks()->where('module_slug', $slug)->first();

        if ($link === null || ! (bool) $link->enabled) {
            return back()->with('error', "Module {$displayName} is not enabled on this product.");
        }

        if ($registry->has($slug)) {
            $driver = $registry->instanceFor($slug);
            if ($driver === null || ! method_exists($driver, 'provision')) {
                return back()->with('error', "Module {$displayName} cannot provision.");
            }
        } else {
            $module = $manager->find($slug);
            if ($module === null || $module->status !== Module::STATUS_ACTIVE) {
                return back()->with('error', 'Module is not active.');
            }
            $displayName = $module->name ?? $displayName;
            $driver = $manager->capabilityInstance($module, 'provisioning');
            if ($driver === null) {
                return back()->with('error', "Module {$displayName} cannot provision.");
            }
        }

        $config = $registry->decryptConfigFor($slug, is_array($link->config ?? null) ? $link->config : []);
        $service = $this->serviceForHosting($hostingAccount, $slug);

        // The VM is named after the product's hostname so host and record
        // agree (HyperV::createRemote reads host_name first).
        if ($validated['action'] === 'create') {
            $config['host_name'] = (string) $hostingAccount->host_domain;
        }

        // Hyper-V power verbs + legacy billing verbs (kept for other modules
        // and old clients). delete stays aliased to terminate.
        $verbMap = [
            'create' => 'provision',
            'start' => 'unsuspend',
            'stop' => 'suspend',
            'restart' => 'restart',
            'delete' => 'terminate',
            'suspend' => 'suspend',
            'unsuspend' => 'unsuspend',
            'terminate' => 'terminate',
        ];
        $verb = $verbMap[$validated['action']] ?? $validated['action'];

        // Power actions on a terminated service would hand out free compute
        // (and Start would even re-activate local billing status below).
        // Create (re-provision) and Delete (cleanup) stay allowed.
        if ($hostingAccount->status === HostingService::STATUS_TERMINATED
            && in_array($validated['action'], ['start', 'stop', 'restart'], true)) {
            $msg = "Service is terminated — {$validated['action']} is refused. Create re-provisions, Delete cleans up.";
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        // Typed confirmation for disruptive actions: the operator must type
        // the visible host_domain, not just click through a dialog.
        if (in_array($validated['action'], ['restart', 'delete'], true)) {
            $expected = (string) $hostingAccount->host_domain;
            if (trim((string) ($validated['confirm'] ?? '')) !== $expected) {
                $msg = "Type '{$expected}' to confirm {$validated['action']}. Action cancelled — nothing was touched.";
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['ok' => false, 'message' => $msg], 422);
                }

                return back()->with('error', $msg);
            }
        }

        // Per-action VHD choice for Hyper-V delete. The form always submits
        // delete_vhd (hidden 0 + checkbox), so an unchecked box genuinely
        // orphans the disk; callers without the key fall back to config.
        if ($validated['action'] === 'delete' && array_key_exists('delete_vhd', $validated)) {
            $config['delete_vhd_on_terminate'] = (bool) $request->boolean('delete_vhd');
        }

        if ($verb === 'restart' && ! method_exists($driver, 'restart')) {
            $msg = "Module {$displayName} does not support restart.";
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $moduleActionEventTypes = [
            'create' => 'provision',
            'start' => 'unsuspend',
            'stop' => 'suspend',
            'restart' => 'restart',
            'delete' => 'terminate',
            'suspend' => 'suspend',
            'unsuspend' => 'unsuspend',
            'terminate' => 'terminate',
        ];
        $moduleActionEventType = $moduleActionEventTypes[$validated['action']] ?? $validated['action'];

        $event = $this->provisioningEvents->begin(
            $moduleActionEventType,
            [
                'module' => $slug,
                'action' => $validated['action'],
                'hosting_account_id' => $hostingAccount->id,
                'order_id' => $hostingAccount->order_id,
                'order_number' => $hostingAccount->order?->order_number,
            ],
            $service->id,
            $hostingAccount->id,
        );

        try {
            /** @var ProvisioningResult $result */
            $result = $driver->{$verb}($service, $config);
        } catch (\Throwable $e) {
            AppLog::provisioning()->error('Hosting module action threw', [
                'hosting_account_id' => $hostingAccount->id,
                'module' => $slug,
                'action' => $verb,
                'error' => $e->getMessage(),
            ]);

            $this->provisioningEvents->fail($event, $e->getMessage());

            // A thrown driver call may still have changed the host; never let
            // the next render replay the pre-action probe.
            $this->vmStatusPresenter->forgetVmState($slug, $hostingAccount->id);

            $msg = "Module action failed: {$e->getMessage()}";
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        // Any module call can change the live VM state; drop the presenter's
        // short probe cache so the post-action render cannot replay it.
        $this->vmStatusPresenter->forgetVmState($slug, $hostingAccount->id);

        if (! $result->success) {
            $this->provisioningEvents->fail($event, $result->message ?? 'Module action failed.');

            $msg = $result->message ?? 'Module action failed.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $this->provisioningEvents->complete($event, $result->message ?? 'ok', is_array($result->data ?? null) ? $result->data : []);

        try {
            $hostingAccount->refresh();

            if (in_array($verb, ['provision', 'unsuspend'], true) && $hostingAccount->status !== HostingService::STATUS_ACTIVE) {
                $this->hostingService->unsuspend($hostingAccount);
            } elseif ($verb === 'suspend' && $hostingAccount->status === HostingService::STATUS_ACTIVE) {
                $this->hostingService->suspend($hostingAccount, 'Module action: '.$slug);
            } elseif ($verb === 'terminate' && $hostingAccount->status !== HostingService::STATUS_TERMINATED) {
                $this->hostingService->terminate($hostingAccount, 'Module action: '.$slug);
            }
            // restart: host power-cycled, local billing status untouched.
        } catch (RuntimeException $e) {
            // Module already succeeded — the local guard (e.g. already in the
            // target status) must not mask that.
            $this->hostingService->audit($hostingAccount, 'hosting.module_action', "Module {$slug} {$verb} succeeded; local status already {$hostingAccount->status}", ['module' => $slug, 'action' => $verb]);
        }

        $this->hostingService->audit($hostingAccount, 'hosting.module_action', "Module {$slug} {$verb}: ".($result->message ?? 'ok'), ['module' => $slug, 'action' => $verb]);

        if ($request->expectsJson() || $request->ajax()) {
            $state = $result->data['state'] ?? null;

            return response()->json(['ok' => true, 'action' => $validated['action'], 'message' => $result->message ?? 'done.', 'state' => $state]);
        }

        if ($verb === 'terminate') {
            return redirect()->route('admin.hosting.index')->with('success', "Module {$displayName} {$validated['action']}: ".($result->message ?? 'done.'));
        }

        return back()->with('success', "Module {$displayName} {$validated['action']}: ".($result->message ?? 'done.'));
    }

    /**
     * Queue a VM power lifecycle verb (start/stop/restart/delete/suspend/
     * unsuspend/terminate/reset_password) through VmOperationDispatcher.
     *
     * The durable event is opened and the job dispatched before returning,
     * so JSON callers get the 202 started contract and form callers get the
     * queued flash — the host result lands on the event, never in the
     * response. Every production guard from the former inline flow stays
     * here in the controller with its exact message and status code.
     *
     * @param  array<string, mixed>  $validated
     */
    private function queueVmOperation(Request $request, HostingAccount $hostingAccount, array $validated, string $slug): RedirectResponse|JsonResponse
    {
        $action = $validated['action'];
        // delete stays aliased to terminate, as in the former inline flow.
        $verb = $action === 'delete' ? 'terminate' : $action;
        $wantsJson = $request->expectsJson() || $request->ajax();

        // Power actions on a terminated service would hand out free compute.
        // Create (re-provision) and Delete (cleanup) stay allowed.
        if ($hostingAccount->status === HostingService::STATUS_TERMINATED
            && in_array($action, ['start', 'stop', 'restart'], true)) {
            $msg = "Service is terminated — {$action} is refused. Create re-provisions, Delete cleans up.";
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        // Typed confirmation for disruptive actions: the operator must type
        // the visible host_domain, not just click through a dialog.
        if (in_array($action, ['restart', 'delete'], true)) {
            $expected = (string) $hostingAccount->host_domain;
            if (trim((string) ($validated['confirm'] ?? '')) !== $expected) {
                $msg = "Type '{$expected}' to confirm {$action}. Action cancelled — nothing was touched.";
                if ($wantsJson) {
                    return response()->json(['ok' => false, 'message' => $msg], 422);
                }

                return back()->with('error', $msg);
            }
        }

        // Guard: a build already queued/running for this account (shared
        // with the client portal through the dispatcher service).
        if ($this->vmBuildDispatcher->isBuildRunning($hostingAccount)) {
            $msg = 'A VM build is already running for this service.';
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $msg], 409);
            }

            return back()->with('error', $msg);
        }

        // Restart needs a driver that implements it (read-only probe — the
        // dispatcher re-resolves everything when it opens the event).
        if ($verb === 'restart') {
            $restartDriver = ComputeDriver::resolve($slug);
            if ($restartDriver === null || ! method_exists($restartDriver, 'restart')) {
                $msg = 'Module '.app(IntegrationRegistry::class)->nameFor($slug).' does not support restart.';
                if ($wantsJson) {
                    return response()->json(['ok' => false, 'message' => $msg], 422);
                }

                return back()->with('error', $msg);
            }
        }

        $options = [];

        // Per-action VHD choice for Hyper-V delete. The form always submits
        // delete_vhd (hidden 0 + checkbox), so an unchecked box genuinely
        // orphans the disk; callers without the key fall back to config.
        if (array_key_exists('delete_vhd', $validated)) {
            $options['delete_vhd'] = (bool) $request->boolean('delete_vhd');
        }

        if ($verb === 'reset_password') {
            $options['new_password'] = $validated['new_password'] ?? null;

            $username = trim((string) ($validated['username'] ?? ''));
            if ($username !== '') {
                $options['username'] = $username;
            }

            $current = (string) ($validated['current_password'] ?? '');
            if ($current !== '') {
                $options['current_password'] = $current;
            }
        }

        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($reason !== '') {
            $options['reason'] = $reason;
        }

        try {
            $event = $this->vmOperationDispatcher->dispatch($hostingAccount, $verb, $options, $request->user()?->id);
        } catch (VmOperationConflictException $e) {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $e->getMessage()], 409);
            }

            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            AppLog::provisioning()->error('Queued VM operation failed', [
                'hosting_account_id' => $hostingAccount->id,
                'module' => $slug,
                'action' => $verb,
                'error' => $e->getMessage(),
            ]);

            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($wantsJson) {
            return response()->json(['ok' => true, 'started' => true, 'event_id' => $event->id, 'action' => $verb], 202);
        }

        $message = ucfirst($action).' queued.';

        if ($verb === 'terminate') {
            return redirect()->route('admin.hosting.index')->with('success', $message);
        }

        return back()->with('success', $message);
    }

    /**
     * ServiceInstance the module operates on: delegated to the shared
     * ManualProvisioner factory so the mirror logic lives in one place.
     */
    private function serviceForHosting(HostingAccount $hostingAccount, string $slug): ServiceInstance
    {
        return $this->manualProvisioner->serviceForHosting($hostingAccount, $slug);
    }

    /**
     * The compute module that owns this account, or null when the account is
     * not a VM service. Mirrors Client\HostingController::computeSlugFor():
     * the server's own type wins (a machine lives on the server it was built
     * on), then the product's provisioning module, then any enabled module
     * link, then the provisioning dispatcher — every candidate gated on
     * ComputeTemplateCatalog::supports() so a non-compute link can never
     * claim the account. Lookup helper only — it never creates anything.
     */
    private function computeSlugForHosting(HostingAccount $hostingAccount): ?string
    {
        $serverType = strtolower(trim((string) ($hostingAccount->server?->server_type ?? '')));

        if (ComputeTemplateCatalog::supports($serverType)) {
            return $serverType;
        }

        $product = $hostingAccount->product;

        if ($product === null) {
            return null;
        }

        $raw = strtolower(trim((string) ($product->provisioning_module ?? '')));

        if (ComputeTemplateCatalog::supports($raw)) {
            return $raw;
        }

        try {
            $links = $product->relationLoaded('moduleLinks')
                ? $product->moduleLinks
                : $product->moduleLinks()->where('enabled', true)->get();

            foreach ($links as $link) {
                if (! (bool) ($link->enabled ?? false)) {
                    continue;
                }

                $slug = strtolower(trim((string) ($link->module_slug ?? '')));

                if (ComputeTemplateCatalog::supports($slug)) {
                    return $slug;
                }
            }
        } catch (\Throwable) {
            // Fall through to the dispatcher fallback below.
        }

        try {
            $dispatcher = app(ProvisioningDispatcher::class);
            $resolved = strtolower(trim((string) ($dispatcher->moduleFor($product) ?? '')));

            if (ComputeTemplateCatalog::supports($resolved)) {
                return $resolved;
            }
        } catch (\Throwable) {
            // An unresolvable dispatcher mapping fails closed below.
        }

        return null;
    }

    /**
     * JSON status/progress API for the admin VM panel. Always 200, never throws.
     */
    public function vmStatus(Request $request, HostingAccount $hostingAccount): JsonResponse
    {
        try {
            $data = $this->vmStatusPresenter->build($hostingAccount, $request->boolean('refresh'));

            return response()->json($data);
        } catch (\Throwable $e) {
            AppLog::provisioning()->warning('vmStatus failed', ['hosting_account_id' => $hostingAccount->id, 'error' => $e->getMessage()]);

            return response()->json(['ok' => true, 'action' => null, 'vm' => ['exists' => false, 'state' => null, 'name' => null, 'vmId' => null, 'probe_error' => null], 'account' => ['status' => $hostingAccount->status], 'credentials' => ['stored' => false, 'username' => 'Administrator'], 'can' => ['create' => true, 'start' => false, 'stop' => false, 'restart' => false, 'delete' => false, 'reset_password' => false], 'reasons' => []]);
        }
    }

    /**
     * Reveal the stored guest Administrator credentials for a VM.
     *
     * WHY on-demand + audited: the password lives encrypted on the
     * PanelAccount and must never be server-rendered into the page HTML —
     * the Credentials modal fetches it here only when the operator clicks
     * Show/Copy. Every successful reveal is audited (best-effort so the
     * audit never blocks the response). Never 500s — unknown states return
     * the 422 {ok:false, stored:false} shape.
     */
    public function vmCredentials(Request $request, HostingAccount $hostingAccount): JsonResponse
    {
        $notStored = static fn (?string $message = null): JsonResponse => response()->json([
            'ok' => false,
            'stored' => false,
            'message' => $message ?? 'No Administrator credentials are stored for this VM.',
        ], 422);

        try {
            $slug = $this->computeSlugForHosting($hostingAccount);

            // Lookup only — a GET must never create a ServiceInstance row
            // (same approach as VmStatusPresenter::panelAccountFor).
            $service = null;
            try {
                if ($hostingAccount->order_id !== null) {
                    $service = ServiceInstance::where('order_id', $hostingAccount->order_id)->first();
                }
                if ($service === null) {
                    $service = ServiceInstance::where('service_tag', 'HOST-'.$hostingAccount->id)->first();
                }
            } catch (\Throwable) {
                $service = null;
            }

            $panel = $service !== null && $slug !== null
                ? PanelAccount::where('service_instance_id', $service->id)->where('panel', $slug)->first()
                : null;

            if ($panel === null) {
                return $notStored();
            }

            $stored = app(VmGuestCredentialStore::class)->read($panel);

            if (($stored['password'] ?? null) === null || $stored['password'] === '') {
                return $notStored();
            }

            $fallbackUsername = $slug === 'hyperv' ? 'Administrator' : 'root';
            $username = ($stored['username'] ?? null) !== null && trim((string) $stored['username']) !== ''
                ? trim((string) $stored['username'])
                : $fallbackUsername;

            try {
                $this->hostingService->audit($hostingAccount, 'hosting.module_action', 'Administrator credentials revealed', ['module' => $slug ?? 'hyperv', 'action' => 'reveal_credentials']);
            } catch (\Throwable) {
                // Audit must never block the response.
            }

            return response()->json([
                'ok' => true,
                'stored' => true,
                'username' => $username,
                'password' => $stored['password'],
            ]);
        } catch (\Throwable $e) {
            AppLog::provisioning()->warning('vmCredentials failed', ['hosting_account_id' => $hostingAccount->id, 'error' => $e->getMessage()]);

            return $notStored();
        }
    }

    public function resetVmPassword(Request $request, HostingAccount $hostingAccount): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
            'current_password' => ['nullable', 'string', 'max:128'],
            'username' => ['nullable', 'string', 'max:64'],
        ]);

        $newPassword = $validated['password'];
        $username = isset($validated['username']) ? trim((string) $validated['username']) : null;
        if ($username === '') {
            $username = null;
        }
        $currentPassword = $validated['current_password'] ?? null;

        // Resolve service + driver for reset (generic compute slug: the first
        // enabled product link with a driver, else the server type).
        $slug = $this->computeSlugForHosting($hostingAccount);

        if ($slug === null) {
            $msg = 'Password reset is not available for this service.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $service = $this->serviceForHosting($hostingAccount, $slug);
        $driver = ComputeDriver::resolve($slug);

        if ($driver === null || ! method_exists($driver, 'resetGuestAdminPassword')) {
            $msg = 'Password reset is not available for this service.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        // The stored-or-current pre-gate is a Hyper-V requirement (PowerShell
        // Direct authenticates inside the guest); host-authoritative drivers
        // such as Proxmox VE need no current password.
        if ($slug === 'hyperv') {
            try {
                $panel = PanelAccount::where('service_instance_id', $service->id)->where('panel', 'hyperv')->first();
                $store = app(VmGuestCredentialStore::class);
                $stored = $panel !== null ? $store->read($panel) : ['username' => null, 'password' => null];
                if (($stored['password'] ?? null) === null && ($currentPassword === null || trim($currentPassword) === '')) {
                    $msg = 'No Administrator credentials are stored for this VM — enter the current password.';
                    if ($request->expectsJson() || $request->ajax()) {
                        return response()->json(['ok' => false, 'message' => $msg], 422);
                    }

                    return back()->with('error', $msg);
                }
            } catch (\Throwable) {
            }
        }

        // Record attempt as provisioning event
        try {
            $event = $this->provisioningEvents->begin('update', [
                'module' => $slug,
                'action' => 'reset_password',
                'hosting_account_id' => $hostingAccount->id,
                'order_id' => $hostingAccount->order_id,
            ], $service->id, $hostingAccount->id);
        } catch (\Throwable $e) {
            AppLog::provisioning()->error('resetVmPassword event begin failed', ['error' => $e->getMessage()]);
            $event = null;
        }

        try {
            $result = $driver->resetGuestAdminPassword($service, $newPassword, $username, $currentPassword);
        } catch (\Throwable $e) {
            if ($event !== null) {
                try {
                    $this->provisioningEvents->fail($event, $e->getMessage());
                } catch (\Throwable) {
                }
            }
            $msg = $e->getMessage();
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        if (! $result->success) {
            if ($event !== null) {
                try {
                    $this->provisioningEvents->fail($event, $result->message ?? 'Password reset failed');
                } catch (\Throwable) {
                }
            }
            $msg = $result->message ?? 'Password reset failed';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        if ($event !== null) {
            try {
                $this->provisioningEvents->complete($event, $result->message ?? 'Administrator password reset', is_array($result->data ?? null) ? $result->data : []);
            } catch (\Throwable) {
            }
        }
        try {
            $this->hostingService->audit($hostingAccount, 'hosting.module_action', $result->message ?? 'Password reset', ['module' => $slug, 'action' => 'reset_password']);
        } catch (\Throwable) {
        }

        $resolvedUsername = $result->data['username'] ?? $username ?? ($slug === 'hyperv' ? 'Administrator' : 'root');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['ok' => true, 'password' => $newPassword, 'username' => $resolvedUsername, 'message' => 'Administrator password reset']);
        }

        return back()->with('success', 'Administrator password reset');
    }

    /**
     * One-click control-panel password change (WHMCS "Change Password" module
     * command). Stores the new value on the account and audits it. The value
     * is persisted exactly like the edit form's password field (existing
     * storage convention — see HostingAccount::$fillable).
     */
    public function changePassword(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $remote = $this->panelActions->changePassword($hostingAccount, $validated['password']);

        if ($remote['attempted'] && ! $remote['success']) {
            return back()->withInput()->withErrors([
                'error' => 'Remote panel password was not changed: '.($remote['message'] ?? 'unknown error'),
            ]);
        }

        try {
            DB::transaction(function () use ($hostingAccount, $validated, $request) {
                $hostingAccount->update(['password' => $validated['password']]);

                $this->hostingService->audit(
                    $hostingAccount,
                    'hosting.password_changed',
                    "Product/Service #{$hostingAccount->id} password changed",
                    ['by' => $request->user()->email],
                );
            });
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['error' => 'Could not change password: '.$e->getMessage()]);
        }

        return back()->with('success', "Product/Service #{$hostingAccount->id} password changed.");
    }

    public function changePackage(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ]);

        $newProduct = Product::findOrFail((int) $validated['product_id']);
        $slug = $this->panelActions->primarySlug($hostingAccount);
        $newSlug = strtolower(trim(explode('|', (string) ($newProduct->provisioning_module ?? ''))[0]));

        if ($slug !== '' && $newSlug === $slug) {
            $package = $this->packageForProduct($newProduct, $slug);

            if ($package === '') {
                return back()->withInput()->withErrors([
                    'error' => "Set the {$slug} package on the new product before changing to it.",
                ]);
            }

            $remote = $this->panelActions->changePackage($hostingAccount, $package);

            if ($remote['attempted'] && ! $remote['success']) {
                return back()->withInput()->withErrors([
                    'error' => 'Remote package was not changed: '.($remote['message'] ?? 'unknown error'),
                ]);
            }
        }

        try {
            $this->hostingService->changePackage($hostingAccount, (int) $validated['product_id']);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Product/Service #{$hostingAccount->id} package changed.");
    }

    /**
     * The remote package name configured on a product's module link.
     */
    private function packageForProduct(Product $product, string $slug): string
    {
        $link = $product->moduleLinks()->where('module_slug', $slug)->first();

        if ($link === null) {
            return '';
        }

        try {
            $config = app(IntegrationRegistry::class)->decryptConfigFor($slug, is_array($link->config) ? $link->config : []);
        } catch (\Throwable) {
            return '';
        }

        return trim((string) ($config['plan'] ?? ''));
    }

    /**
     * A field the request did not post keeps its stored value; a field the
     * request posted empty is cleared.
     *
     * The billing form posts every field, so this only matters for a partial
     * request — and there it is the difference between "change the payment
     * method" and "wipe the payment method, the cycle and the schedule".
     */
    private function keptOrPosted(array $validated, string $key, mixed $current): mixed
    {
        if (! array_key_exists($key, $validated)) {
            return $current;
        }

        return $validated[$key];
    }

    /**
     * Update billing info (Billing tab on the edit page).
     *
     * Persists the account's next due date plus the linked order's billing
     * cycle / next billing date / payment method / subscription id. Because
     * the recurring billing engine reads the order ITEM's schedule (the
     * order row is only a summary — see README "Billing & Recurring"), the
     * item matching this account's product is kept in sync so a cycle or
     * date change actually takes effect on the next renewal.
     */
    public function updateBilling(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'billing_cycle' => ['nullable', Rule::in(Order::BILLING_CYCLES)],
            'next_due_date' => ['nullable', 'date'],
            'next_billing_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'max:100'],
            'subscription_id' => ['nullable', 'string', 'max:255'],
        ]);

        $order = $hostingAccount->order;

        // The recurring engine reads the ITEM's schedule, so its row is the one
        // that may answer for the account — the same line the transaction writes.
        $item = null;
        if ($order !== null) {
            $item = $order->items()->whereNull('product_addon_id')->where('product_id', $hostingAccount->product_id)->first()
                ?? $order->items()->whereNull('product_addon_id')->orderBy('id')->first();
        }

        // The schedule may run backwards, but only with the risk spelled out:
        // a next billing date before the last billing date would re-bill a
        // period the customer has already paid for, and one before the item's
        // next invoice date would re-generate an unbilled period. The date is
        // saved either way; the admin gets a warning instead of a hard block.
        $warnings = [];

        if (array_key_exists('next_billing_date', $validated) && $validated['next_billing_date'] !== null) {
            $postedBillingDate = Carbon::parse($validated['next_billing_date'])->startOfDay();

            if ($order !== null
                && $order->last_billing_date !== null
                && $postedBillingDate->lt($order->last_billing_date->copy()->startOfDay())) {
                $warnings[] = "the renewal date ({$postedBillingDate->toDateString()}) is before the last billing date ({$order->last_billing_date->toDateString()})";
            }

            if ($item !== null
                && $item->next_invoice_date !== null
                && $postedBillingDate->lt($item->next_invoice_date->copy()->startOfDay())) {
                $warnings[] = "the renewal date ({$postedBillingDate->toDateString()}) is before the next invoice date ({$item->next_invoice_date->toDateString()})";
            }
        }

        try {
            DB::transaction(function () use ($hostingAccount, $validated, $request, $order, $item) {
                $hostingAccount->update([
                    'next_due_date' => $this->keptOrPosted($validated, 'next_due_date', $hostingAccount->next_due_date?->toDateString()),
                ]);

                if ($order !== null) {
                    // The recurring engine reads the ITEM's schedule, so that
                    // is what this form edits. The order's date is a summary
                    // of its items and is re-derived, never written from a
                    // form: writing one service's date onto the order moved
                    // every other service on it. Add-on lines carry the
                    // parent service's product_id, so the service line is the
                    // only row that may hold this account's schedule — and
                    // when the account's product no longer matches it (an
                    // upgrade moved the served item to the new product), the
                    // earliest service line on the order answers instead.
                    // ($item is the same line resolved above the guard.)

                    // A posted-but-empty date clears the schedule on purpose
                    // (that is how an admin ends a subscription). An ABSENT
                    // date must not wipe it — and it must not fall back to
                    // the order's summary either, or an unrelated save would
                    // push the summary onto the item.
                    $nextBillingDate = array_key_exists('next_billing_date', $validated)
                        ? $validated['next_billing_date']
                        : $item?->next_billing_date?->toDateString();

                    $nextInvoiceDate = array_key_exists('next_billing_date', $validated)
                        ? $validated['next_billing_date']
                        : $item?->next_invoice_date?->toDateString();

                    $cycle = $validated['billing_cycle'] ?? null;

                    if ($item !== null) {
                        $item->update([
                            'billing_cycle' => $cycle ?? $item->billing_cycle,
                            'next_billing_date' => $nextBillingDate,
                            'next_invoice_date' => $nextInvoiceDate,
                        ]);
                    }

                    // The order's cycle is a summary of its items, the same
                    // way its date is: when the items agree on one cycle, that
                    // is the order's cycle. It is only a fallback for items
                    // that carry none of their own (legacy rows), and then the
                    // form's cycle is the right value.
                    $itemCycles = $order->items()->whereNotNull('billing_cycle')->distinct()->pluck('billing_cycle');

                    $orderCycle = match (true) {
                        $itemCycles->count() === 1 => $itemCycles->first(),
                        $itemCycles->isEmpty() => $cycle ?? $order->billing_cycle,
                        default => $order->billing_cycle,
                    };

                    $order->update([
                        'billing_cycle' => $orderCycle,
                        'payment_method' => $this->keptOrPosted($validated, 'payment_method', $order->payment_method),
                        'subscription_id' => $this->keptOrPosted($validated, 'subscription_id', $order->subscription_id),
                    ]);

                    // The order's summary follows its items (the earliest one).
                    app(BillingService::class)->syncOrderSummary($order);
                }

                $this->hostingService->audit(
                    $hostingAccount,
                    'hosting.billing.updated',
                    "Billing info for Product/Service #{$hostingAccount->id} updated",
                    ['by' => $request->user()->email],
                );
            });
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['error' => 'Could not update billing info: '.$e->getMessage()]);
        }

        if ($warnings !== []) {
            return back()->with('warning', "Billing info for Product/Service {$hostingAccount->username} updated, but ".implode(' and ', $warnings).'.');
        }

        return back()->with('success', "Billing info for Product/Service {$hostingAccount->username} updated.");
    }

    /**
     * JSON endpoint for the searchable "Assign selected" pool on the edit page.
     * Searches the *entire* free pool (not just the first 100), so an address
     * like 10.1.3.133 is findable even when it is not in the initial slice.
     */
    public function searchAvailableIps(Request $request, HostingAccount $hostingAccount): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $subnetId = $request->query('subnet_id');
        $limit = min(100, max(10, (int) $request->query('limit', 100)));

        $query = IpAddress::query()
            ->whereNull('assigned_to_type')
            ->with('subnet:id,name,subnet_cidr');

        if ($subnetId !== null && $subnetId !== '' && ctype_digit((string) $subnetId)) {
            $query->where('subnet_id', (int) $subnetId);
        }

        if ($q !== '') {
            $query->where(function ($qq) use ($q) {
                $qq->where('ip_address', 'like', "%{$q}%")
                    ->orWhereHas('subnet', function ($sq) use ($q) {
                        $sq->where('subnet_cidr', 'like', "%{$q}%")
                            ->orWhere('name', 'like', "%{$q}%");
                    });
            });
        }

        $ips = $query->orderBy('id')->limit($limit)->get(['id', 'subnet_id', 'ip_address', 'ip_version', 'type', 'ptr_record']);

        return response()->json($ips->map(fn ($ip) => [
            'id' => $ip->id,
            'ip_address' => $ip->ip_address,
            'ip_version' => $ip->ip_version,
            'type' => $ip->type,
            'type_label' => ucfirst(str_replace('_', ' ', $ip->type ?? 'available')),
            'ptr_record' => $ip->ptr_record,
            'subnet_name' => $ip->subnet?->name,
            'subnet_cidr' => $ip->subnet?->subnet_cidr,
        ]));
    }

    /**
     * Lease the next N available IPs from the pool to this account (default 1,
     * up to 10 per click).
     */
    public function pullIp(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        try {
            $ips = $this->ipAssignmentService->assignNextAvailableMany($hostingAccount, (int) ($validated['count'] ?? 1));
        } catch (NoAvailableIpException $e) {
            return back()->with('error', $e->getMessage());
        }

        $list = $ips->pluck('ip_address')->implode(', ');
        $n = $ips->count();

        return back()->with('success', $n === 1
            ? "IP {$list} assigned to #{$hostingAccount->id}."
            : "{$n} IPs assigned to #{$hostingAccount->id}: {$list}.");
    }

    /**
     * Lease several specific, currently unassigned IPs at once. Addresses that
     * turn out to be taken are skipped, the rest are assigned.
     */
    public function assignIps(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'ip_address_ids' => ['required', 'array', 'min:1', 'max:50'],
            'ip_address_ids.*' => ['integer', 'exists:ip_addresses,id'],
        ]);

        $result = $this->ipAssignmentService->assignMany($hostingAccount, $validated['ip_address_ids']);

        if ($result['assigned']->isEmpty()) {
            $reasons = array_values(array_unique($result['failed']));

            return back()->with('error', 'None of the selected IPs could be assigned. '.implode(' ', $reasons));
        }

        $message = 'Assigned '.$result['assigned']->count().' IP(s) to #'.$hostingAccount->id.': '
            .$result['assigned']->pluck('ip_address')->implode(', ').'.';

        if ($result['failed'] !== []) {
            $reasons = array_values(array_unique($result['failed']));
            $message .= ' Skipped '.count($result['failed']).' IP(s): '.implode(' ', $reasons);
        }

        return back()->with('success', $message);
    }

    /**
     * Release the selected IP lease(s) back to the pool (no-op when the
     * account holds no matching lease). Accepts either a single
     * ip_address_id or a bulk ip_address_ids[] selection.
     */
    public function releaseIp(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'ip_address_id' => ['nullable', 'integer', 'exists:ip_addresses,id'],
            'ip_address_ids' => ['nullable', 'array', 'max:50'],
            'ip_address_ids.*' => ['integer', 'exists:ip_addresses,id'],
        ]);

        $ids = $validated['ip_address_ids'] ?? array_values(array_filter([$validated['ip_address_id'] ?? null]));

        if ($ids === []) {
            return back()->with('error', 'Select at least one IP lease to release.');
        }

        foreach ($ids as $id) {
            $this->ipAssignmentService->release($hostingAccount, $validated['reason'] ?? null, (int) $id);
        }

        return back()->with('success', count($ids) === 1
            ? "IP lease released from #{$hostingAccount->id}."
            : count($ids)." IP leases released from #{$hostingAccount->id}.");
    }

    /**
     * Recurring amount for an account: the price for the resolved billing
     * cycle. The cycle comes from the linked order when one exists, else the
     * product's default cycle; the price prefers the product_pricing row for
     * that cycle, falling back to the product's flat price. Null when no
     * cycle/price can be resolved (view falls back to 0).
     */
    private function recurringAmountFor(HostingAccount $account): ?float
    {
        $cycle = $account->order_id !== null && $account->order?->billing_cycle
            ? $account->order->billing_cycle
            : $account->product?->billing_cycle;

        if ($cycle === null) {
            return null;
        }

        $price = $account->product?->pricing->firstWhere('billing_cycle', $cycle)?->price
            ?? $account->product?->price;

        return $price === null ? null : (float) $price;
    }

    private function formOptions(): array
    {
        return [
            'customers' => Customer::query()
                ->with('user:id,first_name,last_name,email')
                ->orderBy('id')
                ->get(),
            'products' => Product::query()
                ->where('status', 'active')
                ->whereHas('group', fn ($q) => $q->where('is_hosting', true))
                ->orderBy('name')
                ->get(['id', 'name', 'price', 'billing_cycle', 'provisioning_module']),
            'servers' => Server::query()
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'ip_address', 'server_type']),
        ];
    }

    /**
     * Validation rules. `host_domain` identifies a product on hosting_accounts;
     * it is not unique — the same value may be used by multiple products — and
     * is auto-generated when blank.
     */
    private function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'server_id' => ['nullable', 'integer', 'exists:servers,id'],
            // username is legacy/module-managed — optional, no longer required or unique enforced
            'username' => ['nullable', 'string', 'max:100'],
            // host_domain is the product's identifier across the app — not unique; the same value may be used by multiple products; auto-generated when blank
            'host_domain' => ['nullable', 'string', 'max:255', 'not_regex:/\s/', 'regex:'.HostingAccount::HOST_OR_DOMAIN_PATTERN],
            'username_prefix' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
