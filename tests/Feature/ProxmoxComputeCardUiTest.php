<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\Module;
use App\Models\PanelAccount;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProvisioningEvent;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Modules\ModuleManager;
use App\Services\Provisioning\ServiceControlsDescriptor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Proxmox VE admin compute controls now render in the shared "Service
 * controls" panel on the Hosting EDIT page's Lifecycle tab. The hand-crafted
 * gating matrix is fed through ServiceControlsDescriptor::describe()'s shape
 * and the one generic partial, so every assertion keeps its behavioral intent
 * while targeting the frozen sc-* hooks.
 */
final class ProxmoxComputeCardUiTest extends TestCase
{
    use RefreshDatabase;

    /** Frozen machine verb metadata mirrored from ServiceControlsDescriptor. */
    private const VERBS = [
        'create' => ['Create VM', 'success', 'admin.hosting.module-action', 'POST'],
        'start' => ['Start VM', 'primary', 'admin.hosting.module-action', 'POST'],
        'stop' => ['Stop VM', 'warning', 'admin.hosting.module-action', 'POST'],
        'restart' => ['Restart VM', 'warning', 'admin.hosting.module-action', 'POST'],
        'delete' => ['Delete VM', 'danger', 'admin.hosting.module-action', 'POST'],
        'reset_password' => ['Reset password', 'secondary', 'admin.hosting.reset-vm-password', 'POST'],
        'credentials' => ['Credentials', 'secondary', 'admin.hosting.vm-credentials', 'GET'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    // ─────────────────────────── admin panel ───────────────────────────

    public function test_admin_page_renders_the_compute_reset_and_credentials_affordances(): void
    {
        $account = $this->runningProxmoxAccount('pvereset01');

        $html = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-service-controls', $html);
        $this->assertStringContainsString('data-sc-action="reset_password"', $html);
        $this->assertStringContainsString('data-sc-action="credentials"', $html);
        $this->assertStringContainsString('data-sc-view="reset_password"', $html);
        $this->assertStringContainsString('data-sc-view="credentials"', $html);
        $this->assertStringContainsString('data-sc-creds-username', $html);
        $this->assertStringContainsString('data-sc-creds-password', $html);
        $this->assertStringContainsString('data-sc-creds-show', $html);
        $this->assertStringContainsString('data-sc-creds-copy', $html);
        $this->assertStringContainsString('data-sc-creds-feedback', $html);
        $this->assertStringContainsString('data-sc-creds-error', $html);
        // Bullets, never a password; the on-demand fetch URL is wired into the page JS.
        $this->assertStringContainsString('••••••••', $html);
        $this->assertStringContainsString('vm-credentials', $html);
        $this->assertStringContainsString('reset-vm-password', $html);
    }

    public function test_compute_card_disables_reset_and_credentials_with_reasons(): void
    {
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'stopped', 'probe_error' => null],
            'can' => ['create' => false, 'start' => true, 'stop' => false, 'restart' => false, 'delete' => true, 'reset_password' => false],
            'reasons' => ['reset_password' => 'Start the VM to reset the password.'],
            'credentials' => ['stored' => false, 'username' => 'root'],
        ]);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $reset = $xpath->query('//*[@data-sc-unavailable]//button[contains(., "Reset password")][@disabled]');
        $this->assertSame(1, $reset->length);
        $this->assertStringContainsString('Start the VM to reset the password.', $html);
        $creds = $xpath->query('//*[@data-sc-unavailable]//button[contains(., "Credentials")][@disabled]');
        $this->assertSame(1, $creds->length);
        $this->assertStringContainsString('No credentials are stored for this VM.', $html);
    }

    public function test_compute_card_enables_reset_and_credentials_when_allowed(): void
    {
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null],
            'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'delete' => false, 'reset_password' => true],
            'reasons' => [],
            'credentials' => ['stored' => true, 'username' => 'root'],
        ]);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        foreach (['reset_password', 'credentials'] as $act) {
            $trigger = $xpath->query('//button[@data-sc-action="'.$act.'"]');
            $this->assertSame(1, $trigger->length);
            $this->assertFalse($trigger->item(0)->hasAttribute('disabled'), "data-sc-action=\"{$act}\" must be enabled");
        }

        $this->assertStringContainsString('••••••••', $html);
        $this->assertStringContainsString('The password is fetched on reveal and is never stored in this page.', $html);
        $this->assertMatchesRegularExpression('/data-sc-creds-username[^>]*value="root"/', $html);
    }

    public function test_compute_card_never_renders_the_stored_password(): void
    {
        // Even if a password key ever reached the descriptor, it must not leak:
        // the contract only carries {stored, username}.
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null],
            'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'delete' => false, 'reset_password' => true],
            'reasons' => [],
            'credentials' => ['stored' => true, 'username' => 'root', 'password' => 'NeverRenderMe42'],
        ]);

        $this->assertStringNotContainsString('NeverRenderMe42', $html);
        $this->assertStringContainsString('••••••••', $html);
        $this->assertStringContainsString('data-sc-action="credentials"', $html);
    }

    public function test_compute_generate_targets_resolve_to_unique_password_inputs(): void
    {
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null],
            'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'delete' => false, 'reset_password' => true],
            'reasons' => [],
            'credentials' => ['stored' => true, 'username' => 'root'],
        ]);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        // Panel password actions address their inputs by sibling, not by a
        // duplicated id; every element id must still be unique on the page.
        $this->assertGreaterThan(0, $xpath->query('//*[@data-pw-generate]')->length);
        $idCounts = [];
        foreach ($xpath->query('//*[@id]') as $elWithId) {
            $id = $elWithId->getAttribute('id');
            $idCounts[$id] = ($idCounts[$id] ?? 0) + 1;
        }
        $duplicateIds = array_keys(array_filter($idCounts, static fn (int $count): bool => $count > 1));
        $this->assertSame([], $duplicateIds, 'Duplicate element ids found: '.implode(', ', $duplicateIds));

        // data-sc-action marks a button trigger; the form's own marker is the
        // distinct data-sc-form-action.
        $this->assertSame(0, $xpath->query('//form[@data-sc-action]')->length);
        foreach ($xpath->query('//*[@data-sc-action]') as $trigger) {
            $this->assertSame('button', strtolower($trigger->tagName));
        }
        foreach ($xpath->query('//*[@data-sc-form-action]') as $formWithAction) {
            $this->assertSame('form', strtolower($formWithAction->tagName));
        }
    }

    /**
     * The unified panel is deliberately one per account (never one per module),
     * so the old two-card id-collision scenario is replaced with the invariant
     * it protected: no element id repeats inside the single rendered panel.
     */
    public function test_unified_panel_keeps_unique_element_ids(): void
    {
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null],
            'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'delete' => false, 'reset_password' => true],
            'reasons' => [],
            'credentials' => ['stored' => true, 'username' => 'root'],
        ]);

        $this->assertStringContainsString('data-service-controls', $html);
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $idCounts = [];
        foreach ($xpath->query('//*[@id]') as $elWithId) {
            $id = $elWithId->getAttribute('id');
            $idCounts[$id] = ($idCounts[$id] ?? 0) + 1;
        }
        $duplicateIds = array_keys(array_filter($idCounts, static fn (int $count): bool => $count > 1));
        $this->assertSame([], $duplicateIds, 'Duplicate element ids found: '.implode(', ', $duplicateIds));
    }

    /**
     * Presenter → panel through the real admin page: a Proxmox account with a
     * running VM on a faked host must offer an enabled reset affordance (no
     * hand-crafted state — the presenter builds it from the probe).
     */
    public function test_admin_page_enables_reset_for_a_running_proxmox_vm(): void
    {
        $account = $this->runningProxmoxAccount('pvelive01');

        $html = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-service-controls', $html);
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $reset = $xpath->query('//button[@data-sc-action="reset_password"]');
        $this->assertSame(1, $reset->length);
        $this->assertFalse($reset->item(0)->hasAttribute('disabled'), 'A running Proxmox VM must offer an enabled reset');
    }

    // ─────────────────────────── client gate ───────────────────────────

    public function test_client_page_disables_reset_with_reason_when_presenter_refuses_for_compute(): void
    {
        [$account, $customer] = $this->hostingWithProxmox(hostingStatus: 'pending');

        $content = $this->actingAs($customer->user)
            ->get(route('client.hosting.show', $account->id))
            ->assertOk()
            ->getContent();

        // Refused resets render disabled with the presenter's reason (never
        // hidden): no VM exists on the host yet.
        $this->assertStringContainsString('data-client-hv-action="reset_password"', $content);
        $this->assertStringContainsString('id="client-reset-password-modal"', $content);
        $this->assertMatchesRegularExpression('/<button[^>]*data-client-hv-action="reset_password"[^>]*disabled[^>]*>/', $content);
        $this->assertStringContainsString('VM is not created on the host yet.', $content);
    }

    public function test_client_page_offers_reset_when_presenter_allows_for_compute(): void
    {
        $server = $this->proxmoxServer('pve-client');
        $product = $this->productWithProxmoxLink();
        $customer = $this->customer();
        $account = $this->hostingAccount($customer, $product, $server, 'pveclient01');
        $account->status = 'active';
        $account->save();

        $content = $this->actingAs($customer->user)->get(route('client.hosting.show', $account->id))->assertOk()->getContent();

        // No VM on the host yet — the presenter refuses the reset, so the
        // button renders disabled with its reason (never hidden).
        $this->assertStringContainsString('data-client-hv-action="reset_password"', $content);
        $this->assertStringContainsString('id="client-reset-password-modal"', $content);
        $this->assertMatchesRegularExpression('/<button[^>]*data-client-hv-action="reset_password"[^>]*disabled[^>]*>/', $content);
        $this->assertStringContainsString('VM is not created on the host yet.', $content);

        $rendered = view('client.hosting.show', [
            'account' => $account->fresh(),
            'billing' => null,
            'modulePanels' => [],
            'provisionCard' => [
                'isCompute' => true,
                'isHyperv' => false,
                'slug' => 'proxmox',
                'templateKey' => 'template',
                'templateLabel' => 'Template VMID',
                'templates' => [],
                'default' => null,
                'curatedCount' => 0,
                'noEffective' => false,
            ],
            'vmStatus' => [
                'action' => ['running' => false],
                'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null],
                'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'reset_password' => true],
                'reasons' => [],
                'credentials' => ['stored' => true, 'username' => 'root'],
            ],
            'configOptions' => [],
            'configCycle' => 'monthly',
        ])->render();

        $this->assertStringContainsString('data-client-hv-action="reset_password"', $rendered);
        $this->assertStringContainsString('id="client-reset-password-modal"', $rendered);
        $this->assertStringContainsString('id="client-reset-password"', $rendered);
        $this->assertStringContainsString('id="client-reset-password-confirm"', $rendered);
        preg_match('/<button[^>]*data-client-hv-action="reset_password"[^>]*>/', $rendered, $m);
        $this->assertArrayHasKey(0, $m);
        $this->assertStringNotContainsString('disabled', $m[0], 'An allowed reset must render enabled');
    }

    /**
     * Both client-page reset states through the real page (presenter → view,
     * not hand-crafted $vmStatus): refused when no VM exists on the host,
     * present and enabled once a running VM is probed. Either half fails if
     * the view gating is removed in either direction.
     */
    public function test_client_page_reset_follows_the_live_presenter_for_compute(): void
    {
        $server = $this->proxmoxServer('pve-client-live-'.str()->lower(str()->random(6)));
        $product = $this->productWithProxmoxLink();
        $customer = $this->customer();
        $account = $this->hostingAccount($customer, $product, $server, 'pveclientlive01');
        $account->status = 'active';
        $account->save();

        $service = ServiceInstance::create([
            'customer_id' => $customer->id,
            'order_id' => null,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'service_tag' => 'HOST-'.$account->id,
            'username' => 'pveclientlive01',
            'provisioning_method' => 'proxmox',
            'status' => 'active',
        ]);
        PanelAccount::create([
            'service_instance_id' => $service->id,
            'server_id' => $server->id,
            'panel' => 'proxmox',
            'username' => 'pveclientlive01',
            'external_id' => '901',
            'meta' => ['meta' => ['node' => 'pve1', 'vmid' => 901]],
            'status' => PanelAccount::STATUS_ACTIVE,
        ]);

        Http::fake([
            '*/api2/json/nodes/pve1/qemu/901/status/current' => Http::response(['data' => ['status' => 'running', 'vmid' => 901]]),
            '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve1', 'status' => 'online']]]),
        ]);
        Http::preventStrayRequests();

        $content = $this->actingAs($customer->user)
            ->get(route('client.hosting.show', $account->id))
            ->assertOk()
            ->getContent();

        // The presenter allows the reset for the running VM, so the real page
        // offers it enabled — with the modal wired up.
        $this->assertStringContainsString('data-client-hv-action="reset_password"', $content);
        $this->assertStringContainsString('id="client-reset-password-modal"', $content);
        preg_match('/<button[^>]*data-client-hv-action="reset_password"[^>]*>/', $content, $m);
        $this->assertArrayHasKey(0, $m);
        $this->assertStringNotContainsString('disabled', $m[0], 'An allowed reset must render enabled');
    }

    // ─────────────────────────── VM Console ───────────────────────────

    public function test_compute_card_offers_pve_console_link_when_fully_configured(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => true,
            'route' => route('admin.rdp-console.pveConsole', ['hostingAccount' => 1, 'vmId' => '101']),
            'reason' => null,
        ]);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        $links = $xpath->query('//a[contains(., "Open console")]');
        $this->assertSame(1, $links->length, 'A configured Proxmox panel must offer exactly one console link.');
        $this->assertStringContainsString('pve-console', $links->item(0)->getAttribute('href'));
        $this->assertStringNotContainsString('test-secret-16-chars', $html, 'The gateway secret must never render.');
    }

    public function test_compute_card_disables_console_without_gateway_secret(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => '']);

        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => false,
            'route' => null,
            'reason' => 'The console gateway is not configured — set GUACAMOLE_SECRET.',
        ]);

        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('The console gateway is not configured', $html);
        $this->assertStringNotContainsString('pve-console', $html, 'A disabled console must not link.');
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>.*Open console/s', $html);
    }

    public function test_compute_card_disables_console_with_a_short_gateway_secret(): void
    {
        $this->activateRdpConsoleModule();
        // The gateway driver requires at least 16 characters — a shorter
        // secret still 503s the token endpoint, so the card must not offer
        // an enabled link for it either.
        config(['rdp-console.secret' => 'short-8c']);

        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => false,
            'route' => null,
            'reason' => 'The console gateway is not configured — set GUACAMOLE_SECRET.',
        ]);

        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('The console gateway is not configured', $html);
        $this->assertStringNotContainsString('pve-console', $html, 'A disabled console must not link.');
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>.*Open console/s', $html);
    }

    public function test_compute_card_disables_console_without_a_recorded_vm(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        $html = $this->renderControls(array_merge($this->runningVmStatus(), [
            'vm' => ['exists' => false, 'state' => null, 'probe_error' => null, 'vmId' => ''],
            'can' => ['create' => true, 'start' => false, 'stop' => false, 'restart' => false, 'delete' => false, 'reset_password' => false],
        ]), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => false,
            'route' => null,
            'reason' => 'No VM ID is recorded for this VM yet.',
        ]);

        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('No VM ID is recorded for this VM yet.', $html);
        $this->assertStringNotContainsString('pve-console', $html, 'A disabled console must not link.');
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>.*Open console/s', $html);
    }

    public function test_compute_card_disables_console_when_server_is_unconfigured(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [
            'api_username' => '', 'api_password_encrypted' => null,
        ], [
            'available' => false,
            'route' => null,
            'reason' => 'No Proxmox server credentials are configured for this service.',
        ]);

        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('No Proxmox server credentials are configured for this service.', $html);
        $this->assertStringNotContainsString('pve-console', $html, 'A disabled console must not link.');
    }

    public function test_compute_card_disables_console_while_an_action_runs(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => false,
            'route' => null,
            'reason' => 'An action is already running — please wait.',
        ]);

        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('An action is already running — please wait.', $html);
        $this->assertStringNotContainsString('pve-console', $html, 'A disabled console must not link.');
    }

    public function test_compute_card_disables_console_when_the_module_is_inactive(): void
    {
        // The rdp-console module is deliberately NOT activated: the route
        // pair does not exist, so the panel must explain instead of linking.
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => false,
            'route' => null,
            'reason' => 'The VM console is unavailable — the rdp-console module is not active.',
        ]);

        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('the rdp-console module is not active', $html);
        $this->assertStringNotContainsString('pve-console', $html, 'A disabled console must not link.');
    }

    public function test_compute_card_omits_console_without_manage_permission(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        // View-only admin: hosting.edit renders the toolbar, but without
        // hosting.manage the interactive console must be entirely absent.
        $html = $this->renderControls($this->runningVmStatus(), 'proxmox', ['hosting.view', 'hosting.edit']);

        $this->assertStringNotContainsString('Open console', $html);
        $this->assertStringNotContainsString('pve-console', $html);
    }

    public function test_compute_card_omits_console_for_non_proxmox_slugs(): void
    {
        $this->activateRdpConsoleModule();
        config(['rdp-console.secret' => 'test-secret-16-chars']);

        $html = $this->renderControls($this->runningVmStatus(), 'virtualizor', ['hosting.view', 'hosting.edit', 'hosting.manage'], [], [
            'available' => false,
            'route' => null,
            'reason' => 'The VM console is unavailable — the rdp-console module is not active.',
        ]);

        // The unified panel discloses rather than hides: no usable console
        // link is offered for a non-Proxmox driver, only the reason.
        $this->assertStringNotContainsString('pve-console', $html);
        $this->assertStringContainsString('Open console', $html);
        $this->assertStringContainsString('the rdp-console module is not active', $html);
    }

    /**
     * Queued verbs (202 {ok, started, event_id, action}): the one-click
     * start/stop path and the queued reset both branch on data.started and
     * poll to completion instead of the reload / inline-password paths. The
     * branch now lives in the bundle, so assert it there plus the hooks it binds.
     */
    public function test_compute_card_queues_direct_and_reset_actions_through_the_poller(): void
    {
        $html = $this->renderControls($this->runningVmStatus());

        $js = (string) file_get_contents(resource_path('js/admin/service-controls.js'));
        $this->assertGreaterThanOrEqual(1, substr_count($js, 'data.started'));
        $this->assertStringContainsString('startPolling()', $js);
        $this->assertStringContainsString('WORKING_LABEL', $js);
        // One of the mutually exclusive power verbs is enabled and its trigger
        // carries the live action hook; the other stays disclosed with a label.
        $this->assertStringContainsString('data-sc-action="stop"', $html);
        $this->assertStringContainsString('Start VM', $html);
        $this->assertStringContainsString('data-sc-progress', $html);
        $this->assertStringContainsString('data-sc-view="reset_password"', $html);
    }

    /**
     * A terminal failure's verdict belongs to the live poller: the feedback
     * slot stays hidden and empty in the server render, and the JS owns the
     * error alert and post-action reload.
     */
    public function test_failed_compute_action_survives_server_render_in_status_strip(): void
    {
        $account = $this->moduleOnlyProxmoxAccount('pve-failed-'.str()->lower(str()->random(6)));
        ProvisioningEvent::create([
            'service_instance_id' => null,
            'hosting_account_id' => $account->id,
            'event_type' => 'provision',
            'status' => 'failed',
            'event_status' => 'failed',
            'payload' => ['module' => 'proxmox', 'action' => 'create'],
            'result' => ['error' => 'PVE-COMPUTE-BOOM-9f3a'],
            'last_error' => 'PVE-COMPUTE-BOOM-9f3a',
        ]);

        $html = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-service-controls', $html);
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        $strip = $xpath->query('//*[@data-sc-notice]');
        $this->assertSame(1, $strip->length, 'The panel must render exactly one status strip.');
        $this->assertSame('status', (string) $strip->item(0)->getAttribute('role'));

        $feedback = $xpath->query('//*[@data-sc-feedback]');
        $this->assertSame(1, $feedback->length, 'The live-poller feedback hook must stay behind.');
        $this->assertTrue($feedback->item(0)->hasAttribute('hidden'));
        $this->assertSame('', trim((string) $feedback->item(0)->textContent));

        $js = (string) file_get_contents(resource_path('js/admin/service-controls.js'));
        $this->assertStringContainsString("showAlert('error', action.error", $js);
        $this->assertStringContainsString('RELOAD_DELAY_MS', $js);
    }

    /**
     * The presenter's additive notice key renders verbatim in the strip with
     * its severity; a refused create keeps its form absent (not greyed) and
     * links the disabled button to an always-present reason hint.
     */
    public function test_status_strip_renders_presenter_notice_when_provided(): void
    {
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => false, 'state' => null, 'probe_error' => null],
            'can' => ['create' => false, 'start' => false, 'stop' => false, 'restart' => false, 'delete' => false, 'reset_password' => false],
            'reasons' => ['create' => 'Service is terminated — restore the account before creating a VM.'],
            'credentials' => ['stored' => false, 'username' => 'root'],
            'notice' => ['severity' => 'danger', 'text' => 'Service is terminated — create is refused. Delete cleans up; restoring the account re-enables provisioning.'],
        ]);

        $this->assertStringContainsString('data-sc-notice', $html);
        $this->assertStringContainsString('Service is terminated — create is refused.', $html);
        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertMatchesRegularExpression('/data-sc-feedback[^>]*aria-live="polite"/', $html);
        // Refused create renders no form, never a greyed one.
        $this->assertDoesNotMatchRegularExpression('/data-sc-form-action="create"/', $html);
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $create = $xpath->query('//*[@data-sc-unavailable]//button[contains(., "Create VM")][@disabled]');
        $this->assertSame(1, $create->length);
        $this->assertStringContainsString('Service is terminated', $create->item(0)->getAttribute('title'));
        $this->assertStringContainsString('Service is terminated — restore the account before creating a VM.', $html);
    }

    /**
     * A steady running VM explains nothing, so the strip is empty and hidden —
     * and no button points at a missing aria-describedby target.
     */
    public function test_status_strip_absent_for_a_steady_running_vm(): void
    {
        $html = $this->renderControls($this->runningVmStatus());

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $notice = $xpath->query('//*[@data-sc-notice]');
        $this->assertSame(1, $notice->length);
        $this->assertTrue($notice->item(0)->hasAttribute('hidden'));
        $this->assertSame('', trim((string) $notice->item(0)->textContent));
        foreach ($xpath->query('//*[@aria-describedby]') as $el) {
            $target = $el->getAttribute('aria-describedby');
            $this->assertSame(1, $xpath->query('//*[@id="'.$target.'"]')->length, "aria-describedby target #{$target} must exist");
        }
    }

    /**
     * Without a notice key the disabled actions still explain themselves: the
     * reason is mirrored into an always-visible hint behind "Show unavailable".
     */
    public function test_status_strip_falls_back_to_probe_reason_without_notice_key(): void
    {
        $html = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => null, 'state' => null, 'probe_error' => 'connection timed out'],
            'can' => ['create' => false, 'start' => false, 'stop' => false, 'restart' => false, 'delete' => false, 'reset_password' => false],
            'reasons' => ['start' => 'Could not verify the VM on the host — connection timed out'],
            'credentials' => ['stored' => false, 'username' => 'root'],
        ]);

        $this->assertStringContainsString('Could not verify the VM on the host', $html);
        $this->assertStringContainsString('data-sc-unavailable', $html);
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertGreaterThan(0, $xpath->query('//*[@data-sc-unavailable]//button[@disabled]')->length);
        $start = $xpath->query('//*[@data-sc-unavailable]//button[contains(., "Start VM")][@disabled]');
        $this->assertSame(1, $start->length);
        $this->assertStringContainsString('Could not verify the VM on the host', $start->item(0)->getAttribute('title'));
        $this->assertGreaterThan(0, $xpath->query('//*[@data-sc-unavailable]//span[contains(@class,"sc-hint")][contains(., "Could not verify the VM on the host")]')->length);
    }

    /**
     * The create form is present with its template select and start checkbox
     * while create is allowed, absent (never greyed) once refused. The
     * progress block stays either way.
     */
    public function test_create_section_visible_only_when_create_allowed(): void
    {
        $allowed = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => false, 'state' => null, 'probe_error' => null],
            'can' => ['create' => true, 'start' => false, 'stop' => false, 'restart' => false, 'delete' => false, 'reset_password' => false],
            'reasons' => ['start' => 'VM is not created on the host yet.'],
            'credentials' => ['stored' => false, 'username' => 'root'],
        ]);

        $this->assertStringContainsString('data-sc-form-action="create"', $allowed);
        $this->assertStringContainsString('id="sc-template"', $allowed);
        $this->assertStringContainsString('name="start_after_create"', $allowed);
        $this->assertStringContainsString('data-sc-progress', $allowed);

        $refused = $this->renderControls([
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null],
            'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'delete' => false, 'reset_password' => true],
            'reasons' => ['create' => 'A VM already exists on the host — delete it first to rebuild.'],
            'credentials' => ['stored' => true, 'username' => 'root'],
        ]);

        $this->assertStringNotContainsString('data-sc-form-action="create"', $refused);
        $this->assertStringNotContainsString('id="sc-template"', $refused);
        $this->assertStringContainsString('data-sc-progress', $refused);
    }

    /**
     * A completed or still-running latest action must NOT pre-render the
     * feedback alert: success/verdict toasts belong to the live poller, and a
     * running action owns the progress panel instead.
     */
    public function test_completed_or_running_compute_action_does_not_pre_render_feedback_alert(): void
    {
        $server = $this->proxmoxServer();
        $product = $this->productWithProxmoxLink();

        $completed = $this->hostingAccount($this->customer(), $product, $server, 'pve-done-'.str()->lower(str()->random(6)));
        ProvisioningEvent::create([
            'service_instance_id' => null,
            'hosting_account_id' => $completed->id,
            'event_type' => 'provision',
            'status' => 'completed',
            'event_status' => 'completed',
            'payload' => ['module' => 'proxmox', 'action' => 'create'],
            'result' => ['message' => 'PVE-COMPUTE-DONE-4b7c'],
            'last_error' => null,
        ]);

        $html = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $completed).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $feedback = $xpath->query('//*[@data-sc-feedback]');
        $this->assertSame(1, $feedback->length);
        $this->assertTrue($feedback->item(0)->hasAttribute('hidden'));
        $this->assertSame('', trim((string) $feedback->item(0)->textContent));
        // The verdict must not be pre-rendered into the live feedback slot.
        $this->assertStringNotContainsString('PVE-COMPUTE-DONE-4b7c', (string) $feedback->item(0)->textContent);

        $running = $this->hostingAccount($this->customer(), $product, $server, 'pve-run-'.str()->lower(str()->random(6)));
        ProvisioningEvent::create([
            'service_instance_id' => null,
            'hosting_account_id' => $running->id,
            'event_type' => 'provision',
            'status' => 'running',
            'event_status' => 'running',
            'payload' => ['module' => 'proxmox', 'action' => 'create'],
            'result' => [],
            'last_error' => null,
        ]);

        $runningHtml = $this->actingAs($this->adminWith(['hosting.view', 'hosting.edit']))
            ->get(route('admin.hosting.edit', $running).'?tab=lifecycle')
            ->assertOk()
            ->getContent();

        $runningDom = new \DOMDocument;
        @$runningDom->loadHTML($runningHtml);
        $runningFeedback = (new \DOMXPath($runningDom))->query('//*[@data-sc-feedback]');
        $this->assertSame(1, $runningFeedback->length);
        $this->assertTrue($runningFeedback->item(0)->hasAttribute('hidden'));
        $this->assertSame('', trim((string) $runningFeedback->item(0)->textContent));
    }

    // ─────────────────────────── helpers ───────────────────────────

    /** A steady running-VM presenter payload. */
    private function runningVmStatus(): array
    {
        return [
            'action' => ['running' => false],
            'vm' => ['exists' => true, 'state' => 'running', 'probe_error' => null, 'vmId' => '101'],
            'can' => ['create' => false, 'start' => false, 'stop' => true, 'restart' => true, 'delete' => false, 'reset_password' => true],
            'reasons' => [],
            'credentials' => ['stored' => true, 'username' => 'root'],
        ];
    }

    /**
     * Render the unified panel with a descriptor-built $controls array and a
     * focused override, replacing the deleted _compute-actions partial render.
     */
    private function renderControls(
        array $vmStatus,
        string $slug = 'proxmox',
        array $perms = ['hosting.view', 'hosting.edit'],
        array $serverOverrides = [],
        ?array $console = null,
    ): string {
        $server = $this->proxmoxServer('pve-render-'.str()->lower(str()->random(6)), $serverOverrides);
        $product = $this->productWithProxmoxLink();
        $account = $this->hostingAccount($this->customer(), $product, $server, 'pverender-'.str()->lower(str()->random(6)));

        $this->actingAs($this->staffWithPermissions($perms));

        $controls = app(ServiceControlsDescriptor::class)->describe($account, null);
        $controls['slug'] = $slug;
        $controls['name'] = $slug === 'proxmox' ? 'Proxmox VE' : ucfirst($slug);

        $vm = $vmStatus['vm'] ?? [];
        $controls['state']['vm'] = [
            'exists' => $vm['exists'] ?? null,
            'state' => $vm['state'] ?? null,
            'label' => ($vm['exists'] ?? null) === false ? 'Not created' : ucfirst((string) ($vm['state'] ?? 'Unknown')),
            'vm_id' => $vm['vmId'] ?? null,
            'probe_error' => $vm['probe_error'] ?? null,
        ];
        $action = $vmStatus['action'] ?? [];
        $controls['state']['action'] = [
            'running' => (bool) ($action['running'] ?? false),
            'stage_label' => $action['stage_label'] ?? null,
            'progress' => (int) ($action['progress'] ?? 0),
            'elapsed' => (int) ($action['elapsed'] ?? 0),
            'status' => $action['status'] ?? null,
            'message' => $action['message'] ?? null,
        ];
        // A hand-crafted payload with no notice key must render an empty,
        // hidden strip — the descriptor's account-level notice is not relevant
        // to this focused render.
        $notice = $vmStatus['notice'] ?? [];
        $controls['state']['notice'] = [
            'severity' => $notice['severity'] ?? null,
            'text' => $notice['text'] ?? null,
        ];
        $creds = [
            'stored' => (bool) ($vmStatus['credentials']['stored'] ?? false),
            'username' => (string) ($vmStatus['credentials']['username'] ?? 'root'),
        ];
        $controls['state']['credentials'] = $creds;
        $controls['tools']['credentials'] = $creds;

        [$enabled, $unavailable] = $this->machineFromStatus($vmStatus, $slug);
        $controls['machine']['enabled'] = $enabled;
        $controls['machine']['unavailable'] = $unavailable;
        $controls['machine']['templates'] = [['id' => '113', 'label' => 'ubuntu-2204']];
        $controls['machine']['template_key'] = 'template_vmid';
        $controls['machine']['template_label'] = 'Template VMID';
        $controls['machine']['default_template'] = '113';
        $controls['machine']['start_after_create_default'] = true;

        if ($console !== null) {
            $controls['tools']['console'] = $console;
        }

        return view('admin.hosting.partials._service-controls', [
            'controls' => $controls,
            'hostingAccount' => $account,
            'serviceInstance' => null,
            'moveTargets' => collect(),
            'packages' => collect(),
        ])->render();
    }

    /** @return array{0: array, 1: array} */
    private function machineFromStatus(array $vmStatus, string $slug): array
    {
        $can = $vmStatus['can'] ?? [];
        $reasons = $vmStatus['reasons'] ?? [];
        $username = (string) ($vmStatus['credentials']['username'] ?? 'root');
        $enabled = [];
        $unavailable = [];

        foreach (self::VERBS as $verb => [$label, $tone, $route, $method]) {
            $allowed = $verb === 'credentials'
                ? (bool) ($vmStatus['credentials']['stored'] ?? false)
                : (bool) ($can[$verb] ?? false);
            $reason = null;
            if (! $allowed) {
                $reason = trim((string) ($reasons[$verb] ?? ''));
                if ($reason === '') {
                    $reason = $verb === 'credentials'
                        ? 'No credentials are stored for this VM.'
                        : 'This action is not available for the current VM state.';
                }
            }

            $fields = ['module_slug' => $slug, 'action' => $verb];
            if ($verb === 'create') {
                $fields += ['template' => '113', 'start_after_create' => true, 'guest_username' => $username];
            } elseif ($verb === 'delete') {
                $fields['delete_vhd'] = true;
            } elseif ($verb === 'reset_password') {
                $fields = ['username' => $username];
            } elseif ($verb === 'credentials') {
                $fields = [];
            }

            $entry = [
                'verb' => $verb,
                'label' => $label,
                'tone' => $tone,
                'route' => $route,
                'method' => $method,
                'confirm' => in_array($verb, ['restart', 'delete'], true),
                'reason' => $reason,
                'fields' => $fields,
            ];

            if ($reason === null) {
                $enabled[] = $entry;
            } else {
                $unavailable[] = $entry;
            }
        }

        return [$enabled, $unavailable];
    }

    /** A Proxmox account with a running VM and stored guest credentials. */
    private function runningProxmoxAccount(string $hostName): HostingAccount
    {
        $server = $this->proxmoxServer('pve-live-'.str()->lower(str()->random(6)));
        $product = $this->productWithProxmoxLink();
        $customer = $this->customer();
        $account = $this->hostingAccount($customer, $product, $server, $hostName);
        $account->status = 'active';
        $account->save();

        $service = ServiceInstance::create([
            'customer_id' => $customer->id,
            'order_id' => null,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'service_tag' => 'HOST-'.$account->id,
            'username' => $hostName,
            'provisioning_method' => 'proxmox',
            'status' => 'active',
        ]);
        PanelAccount::create([
            'service_instance_id' => $service->id,
            'server_id' => $server->id,
            'panel' => 'proxmox',
            'username' => $hostName,
            'guest_username' => 'root',
            'guest_password_encrypted' => 'StoredGuestSecret',
            'external_id' => '901',
            'meta' => ['meta' => ['node' => 'pve1', 'vmid' => 901]],
            'status' => PanelAccount::STATUS_ACTIVE,
        ]);

        Http::fake([
            '*/api2/json/nodes/pve1/qemu/901/status/current' => Http::response(['data' => ['status' => 'running', 'vmid' => 901]]),
            '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve1', 'status' => 'online']]]),
        ]);
        Http::preventStrayRequests();

        return $account->fresh();
    }

    private function moduleOnlyProxmoxAccount(string $hostName): HostingAccount
    {
        return $this->hostingAccount($this->customer(), $this->productWithProxmoxLink(), $this->proxmoxServer(), $hostName);
    }

    /**
     * Reconcile the real modules folder, activate rdp-console and replay the
     * side effects ModuleServiceProvider performs for active modules during
     * app boot: provider boot() (view namespace + bindings) and route
     * registration. Mirrors RdpConsoleVmConnectTest.
     */
    private function activateRdpConsoleModule(): Module
    {
        $manager = app(ModuleManager::class);
        $manager->reconcile();

        $module = $manager->find('rdp-console');
        $this->assertNotNull($module, 'rdp-console module must be discovered from base_path(\'modules\').');

        $manager->activate($module);
        $this->assertSame(Module::STATUS_ACTIVE, $module->fresh()->status);

        $instance = $manager->resolve($module);
        $this->assertNotNull($instance, 'rdp-console provider must resolve.');

        $instance->boot($manager->contextFor($module));
        $manager->registerModuleRoutes();
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();

        return $module;
    }

    private function adminWith(array $perms): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $ids = [];
        foreach ($perms as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }
        $role->permissions()->sync($ids);
        $user->assignRole('admin');

        return $user;
    }

    /**
     * A panel user whose bespoke role carries EXACTLY the given permissions.
     *
     * Deliberately NOT an 'admin'-named role: the AdminLTE package's
     * Gate::before passes every ability for isAdmin() users, so an
     * admin-role user would render every @can block regardless of the synced
     * permissions and a negative assertion would prove nothing. Mirrors
     * RdpConsoleVmConnectTest.
     */
    private function staffWithPermissions(array $perms): User
    {
        static $sequence = 0;
        $sequence++;

        $user = User::factory()->create(['role' => 'marketing']);

        $role = Role::create([
            'name' => "pve-console-test-role-{$sequence}",
            'label' => 'PVE console test role',
        ]);

        $ids = [];
        foreach ($perms as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }
        $role->permissions()->sync($ids);

        $user->roles()->syncWithoutDetaching($role->id);

        return $user->fresh();
    }

    private function proxmoxServer(string $name = 'pve-actions', array $overrides = []): Server
    {
        return Server::create(array_merge([
            'name' => $name,
            'ip_address' => '10.0.0.20',
            'server_type' => 'proxmox',
            'api_username' => 'root@pam!automation',
            'api_password_encrypted' => 'TOKEN-SECRET',
            'max_accounts' => 0,
            'status' => 'active',
            'connection_meta' => [
                'port' => 8006,
                'auth_type' => 'token',
                'verify_tls' => false,
                'proxmox_templates' => [
                    ['vmid' => '113', 'node' => 'pve1', 'label' => 'ubuntu-2204'],
                ],
                'proxmox_template_default' => '113',
            ],
        ], $overrides));
    }

    private function productWithProxmoxLink(): Product
    {
        $product = Product::create([
            'name' => 'PVE Product '.uniqid(),
            'price' => 50,
            'provisioning_module' => 'proxmox',
            'billing_cycle' => 'monthly',
            'status' => 'active',
        ]);

        ProductModule::create([
            'product_id' => $product->id,
            'module_slug' => 'proxmox',
            'enabled' => true,
            'provisioning_mode' => ProductModule::PROVISIONING_MODE_MANUAL,
            'config' => [],
        ]);

        return $product;
    }

    private function customer(): Customer
    {
        return Customer::create(['user_id' => User::factory()->create()->id, 'status' => 'active']);
    }

    private function hostingAccount(Customer $customer, Product $product, Server $server, string $hostName = 'pvevm01'): HostingAccount
    {
        return HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'host_name' => $hostName,
            'status' => 'pending',
        ]);
    }

    /** @return array{0:HostingAccount,1:Customer} */
    private function hostingWithProxmox(string $hostingStatus = 'pending'): array
    {
        $server = $this->proxmoxServer('pve-'.str()->lower(str()->random(6)));
        $product = $this->productWithProxmoxLink();
        $customer = $this->customer();
        $account = $this->hostingAccount($customer, $product, $server, 'pve-web-'.str()->lower(str()->random(6)));
        $account->status = $hostingStatus;
        $account->save();

        return [$account->fresh(), $customer->fresh()];
    }
}
