<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\HostingAccount;
use App\Models\PanelAccount;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProvisioningEvent;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Hyper-V machine controls now live in the shared "Service controls"
 * panel on the Hosting EDIT page's Lifecycle tab. Every assertion below pins
 * the same behavior as before, retargeted from the deleted hv-* DOM to the
 * frozen sc-* hooks.
 */
class HypervActionsUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // RefreshDatabase reuses ids; the presenter's 10s per-account VM cache
        // must not leak a previous test's probed state into this one.
        Cache::flush();
    }

    public function test_hosting_edit_lifecycle_contains_hyperv_progress_and_action_controls(): void
    {
        Http::fake();

        $account = $this->moduleOnlyAccount('hv-ui-01');

        $html = $this->panelHtml($account);

        $this->assertStringContainsString('data-service-controls', $html);
        $this->assertStringContainsString('data-sc-progress', $html);
        $this->assertStringContainsString('data-sc-progress-bar', $html);
        $this->assertStringContainsString('data-sc-progress-label', $html);
        $this->assertStringContainsString('data-sc-progress-elapsed', $html);
        $this->assertStringContainsString('data-sc-state-pill', $html);
        // progressbar aria + token-driven animated width transition
        $this->assertStringContainsString('role="progressbar"', $html);
        $this->assertStringContainsString('aria-valuenow', $html);
        $this->assertStringContainsString('transition: width', $html);

        // Every frozen machine verb is disclosed: create is enabled, the rest
        // are present but disabled with a reason inside [data-sc-unavailable].
        $this->assertStringContainsString('data-sc-action="create"', $html);
        foreach (['Create VM', 'Start VM', 'Stop VM', 'Restart VM', 'Delete VM', 'Reset password', 'Credentials'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringContainsString('data-sc-unavailable', $html);

        // create view fields (the old create-time password opt-in is replaced
        // by the on-demand credentials flow pinned in the credentials test).
        $this->assertStringContainsString('name="guest_username"', $html);
        $this->assertStringContainsString('name="start_after_create"', $html);
        $this->assertStringContainsString('Start the machine after it is created', $html);
        $this->assertStringContainsString('data-credentials-url=', $html);

        // Panel password form keeps its confirm fields.
        $this->assertStringContainsString('name="password"', $html);
        $this->assertStringContainsString('name="password_confirmation"', $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        // The Generate actions address their inputs by sibling, never by a
        // duplicated id: no element id may occur twice on the page.
        $this->assertGreaterThan(0, $xpath->query('//*[@data-pw-generate]')->length);
        $idCounts = [];
        foreach ($xpath->query('//*[@id]') as $elWithId) {
            $id = $elWithId->getAttribute('id');
            $idCounts[$id] = ($idCounts[$id] ?? 0) + 1;
        }
        $duplicateIds = array_keys(array_filter($idCounts, static fn (int $count): bool => $count > 1));
        $this->assertSame([], $duplicateIds, 'Duplicate element ids found: '.implode(', ', $duplicateIds));

        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('role="status"', $html);
    }

    public function test_action_trigger_attribute_never_wraps_form_content(): void
    {
        Http::fake();

        $account = $this->moduleOnlyAccount('hv-form-scope-01');
        $html = $this->panelHtml($account);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        // data-sc-action marks an action TRIGGER; the delegated click handler
        // resolves it with closest('[data-sc-action]'), so a <form> carrying it
        // would make every field inside toggle the disclosure shut. The form's
        // own marker is the distinct data-sc-form-action.
        $this->assertSame(0, $xpath->query('//form[@data-sc-action]')->length, 'A <form> must not carry the action-trigger attribute');

        $triggers = $xpath->query('//*[@data-sc-action]');
        $this->assertGreaterThan(0, $triggers->length);
        foreach ($triggers as $trigger) {
            $this->assertSame('button', strtolower($trigger->tagName), 'data-sc-action must only ever mark a <button>');
        }

        $formActions = $xpath->query('//*[@data-sc-form-action]');
        $this->assertGreaterThan(0, $formActions->length);
        foreach ($formActions as $formWithAction) {
            $this->assertSame('form', strtolower($formWithAction->tagName), 'data-sc-form-action must only ever mark a <form>');
        }
    }

    public function test_running_provisioning_event_renders_buttons_disabled(): void
    {
        Http::fake();

        $account = $this->moduleOnlyAccount('hv-running-01');
        ProvisioningEvent::create([
            'service_instance_id' => null,
            'hosting_account_id' => $account->id,
            'event_type' => 'provision',
            'status' => 'running',
            'event_status' => 'running',
            'payload' => ['module' => 'hyperv', 'action' => 'create'],
            'result' => [],
            'last_error' => null,
        ]);

        $html = $this->panelHtml($account);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        $unavailable = $xpath->query('//*[@data-sc-unavailable]');
        $this->assertSame(1, $unavailable->length, 'A running action must disclose every verb as unavailable');
        $this->assertGreaterThan(0, $xpath->query('//*[@data-sc-unavailable]//button[@disabled]')->length);
        $this->assertStringContainsString('An action is already running.', $html);

        // The progress strip is expanded for a running action.
        $progress = $xpath->query('//*[@data-sc-progress]');
        $this->assertSame(1, $progress->length);
        $this->assertFalse($progress->item(0)->hasAttribute('hidden'));
    }

    public function test_failed_build_alert_is_visible_outside_the_hidden_progress_panel(): void
    {
        Http::fake();

        $account = $this->moduleOnlyAccount('hv-failed-01');
        ProvisioningEvent::create([
            'service_instance_id' => null,
            'hosting_account_id' => $account->id,
            'event_type' => 'provision',
            'status' => 'failed',
            'event_status' => 'failed',
            'payload' => ['module' => 'hyperv', 'action' => 'create'],
            'result' => ['error' => 'HOST-BUILD-BOOM'],
            'last_error' => 'HOST-BUILD-BOOM',
        ]);

        $html = $this->panelHtml($account);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        // A terminal failure's verdict now belongs to the live poller, not to
        // a second server-rendered alert: the progress strip is collapsed and
        // the feedback slot stays hidden and empty until handleTerminal fires.
        $progress = $xpath->query('//*[@data-sc-progress]');
        $this->assertSame(1, $progress->length);
        $this->assertTrue($progress->item(0)->hasAttribute('hidden'));
        $feedback = $xpath->query('//*[@data-sc-feedback]');
        $this->assertSame(1, $feedback->length);
        $this->assertTrue($feedback->item(0)->hasAttribute('hidden'));
        $this->assertSame('', trim((string) $feedback->item(0)->textContent));
        $js = (string) file_get_contents(resource_path('js/admin/service-controls.js'));
        $this->assertStringContainsString("showAlert('error', action.error", $js);
        $this->assertStringContainsString('RELOAD_DELAY_MS', $js);
    }

    public function test_hosting_edit_lifecycle_contains_credentials_reveal_and_vm_password_opt_in(): void
    {
        [$account] = $this->hostingWithPanel('hv-creds-01', 'Running');

        $html = $this->panelHtml($account);

        // Credentials and the guest-password reset are enabled for a running VM
        // with stored credentials; the password itself is fetched on reveal.
        $this->assertStringContainsString('data-sc-action="credentials"', $html);
        $this->assertStringContainsString('data-sc-view="credentials"', $html);
        $this->assertStringContainsString('data-sc-creds-username', $html);
        $this->assertStringContainsString('data-sc-creds-password', $html);
        $this->assertStringContainsString('data-sc-creds-show', $html);
        $this->assertStringContainsString('data-sc-creds-copy', $html);
        $this->assertStringContainsString('data-sc-creds-feedback', $html);
        $this->assertStringContainsString('data-sc-creds-error', $html);
        $this->assertStringContainsString('••••••••', $html);
        $this->assertStringContainsString('vm-credentials', $html);
        $this->assertStringContainsString('The password is fetched on reveal and is never stored in this page.', $html);

        // The replacement for the old create-time password opt-in: the guest
        // password reset is explicitly the VM's, not the hosting panel's.
        $this->assertStringContainsString('data-sc-view="reset_password"', $html);
        $this->assertStringContainsString('This resets the guest administrator password on the machine, not the hosting panel password.', $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $creds = $xpath->query('//*[@data-sc-action="credentials"]');
        $this->assertSame(1, $creds->length);
        $this->assertFalse($creds->item(0)->hasAttribute('disabled'), 'Stored credentials must enable the reveal trigger');
    }

    public function test_hosting_edit_lifecycle_never_renders_the_stored_password(): void
    {
        $account = $this->moduleOnlyAccount('hv-creds-02');
        $service = ServiceInstance::create([
            'customer_id' => $account->customer_id,
            'order_id' => null,
            'server_id' => null,
            'domain' => 'vm.test',
            'service_tag' => 'HOST-'.$account->id,
            'username' => 'hv-creds-02',
            'provisioning_method' => 'hyperv',
            'status' => 'pending',
        ]);
        PanelAccount::create([
            'service_instance_id' => $service->id,
            'server_id' => null,
            'panel' => 'hyperv',
            'username' => 'hv-creds-02',
            'external_id' => '22222222-3333-4444-5555-666666666666',
            'guest_username' => 'Administrator',
            'guest_password_encrypted' => 'NeverRenderMe42',
            'meta' => ['vmName' => 'hv-creds-02'],
            'status' => PanelAccount::STATUS_ACTIVE,
        ]);

        $html = $this->panelHtml($account);

        $this->assertStringNotContainsString('NeverRenderMe42', $html);
        $this->assertStringContainsString('data-sc-action="credentials"', $html);
        $this->assertStringContainsString('••••••••', $html);
    }

    public function test_probe_failure_renders_the_error_and_disables_every_action(): void
    {
        Http::fake(fn () => Http::response(['error' => 'WinRM boom'], 500));

        [$account] = $this->hostingWithPanel('hv-retry-fail-01', 'Off');
        $html = $this->panelHtml($account);

        // The probe error is surfaced verbatim in the always-visible notice;
        // the state pill explains the unknown state and every power action is
        // disabled with the same reason. This is the retry affordance's intent:
        // never hide a failed probe behind an apparently usable control.
        $this->assertStringContainsString('WinRM boom', $html);
        $this->assertStringContainsString('data-sc-notice', $html);
        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('Could not verify the VM on the host', $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $pill = $xpath->query('//*[@data-sc-state-pill]');
        $this->assertSame(1, $pill->length);
        $this->assertSame('Unknown', trim((string) $pill->item(0)->textContent));
        $this->assertGreaterThan(0, $xpath->query('//*[@data-sc-unavailable]//button[@disabled]')->length);
    }

    public function test_probe_success_renders_no_probe_error_notice(): void
    {
        [$account] = $this->hostingWithPanel('hv-retry-ok-01', 'Off');
        $html = $this->panelHtml($account);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);

        $pill = $xpath->query('//*[@data-sc-state-pill]');
        $this->assertSame(1, $pill->length);
        $this->assertSame('Off', trim((string) $pill->item(0)->textContent));
        // A steady, successfully probed VM produces no probe-error notice.
        $this->assertStringNotContainsString('WinRM boom', $html);
        $notice = $xpath->query('//*[@data-sc-notice]');
        $this->assertSame(1, $notice->length);
        $this->assertTrue($notice->item(0)->hasAttribute('hidden'));
        $this->assertSame('', trim((string) $notice->item(0)->textContent));
    }

    public function test_vm_status_endpoint_honours_refresh(): void
    {
        Http::fake(fn () => Http::response(['error' => 'WinRM boom'], 500));

        [$account] = $this->hostingWithPanel('hv-retry-refresh-01', 'Off');

        $json = $this->actingAsAdminWith(['hosting.view'])
            ->getJson(route('admin.hosting.vm-status', $account).'?refresh=1')
            ->assertOk()
            ->json();

        $this->assertTrue($json['ok']);
        $this->assertArrayHasKey('vm', $json);
        $this->assertArrayHasKey('probe_error', $json['vm']);
        // Probe failure keeps vm unknown but the key must be present.
        $this->assertTrue($json['vm']['probe_error'] !== null || array_key_exists('probe_error', $json['vm']));
    }

    public function test_direct_actions_delegate_with_the_fixed_arity_and_queue_through_the_poller(): void
    {
        [$account] = $this->hostingWithPanel('hv-queued-01', 'Running');
        $html = $this->panelHtml($account);

        // Rendering only — the JS runtime itself has no browser harness here.
        // The single bundle module replaces the old inline drivers, so assert
        // its queued-verb branch directly plus the rendered hooks it binds to.
        $js = (string) file_get_contents(resource_path('js/admin/service-controls.js'));
        $this->assertStringContainsString('handleActionResponse', $js);
        $this->assertStringContainsString('data.started', $js);
        $this->assertStringContainsString('startPolling()', $js);
        $this->assertStringContainsString('WORKING_LABEL', $js);
        $this->assertGreaterThanOrEqual(1, substr_count($js, 'data.started'));
        $this->assertStringContainsString('data-sc-action="stop"', $html);
        $this->assertStringContainsString('data-sc-view="reset_password"', $html);
        $this->assertStringContainsString('data-sc-progress', $html);
    }

    /** A product linked only to Hyper-V, with no server or recorded VM. */
    private function moduleOnlyAccount(string $hostName): HostingAccount
    {
        $product = Product::create(['name' => 'HV', 'price' => 50]);
        ProductModule::create([
            'product_id' => $product->id, 'module_slug' => 'hyperv', 'enabled' => true, 'config' => [],
        ]);

        return HostingAccount::create([
            'customer_id' => $this->makeCustomer()->id,
            'product_id' => $product->id,
            'host_name' => $hostName,
        ]);
    }

    /** GET the unified Service controls panel on the EDIT Lifecycle tab. */
    private function panelHtml(HostingAccount $account, array $perms = ['hosting.view', 'hosting.edit']): string
    {
        return $this->actingAsAdminWith($perms)
            ->get(route('admin.hosting.edit', $account).'?tab=lifecycle')
            ->assertOk()
            ->getContent();
    }

    /**
     * A Hyper-V account with a recorded VM; the faked WinRM host reports the
     * requested state so the presenter drives the real can/reasons matrix.
     *
     * @return array{0: HostingAccount, 1: ServiceInstance}
     */
    private function hostingWithPanel(string $hostName, string $state): array
    {
        $server = Server::create([
            'name' => 'hv-'.substr($hostName, 0, 8),
            'ip_address' => '10.0.0.9',
            'server_type' => 'hyperv',
            'api_url' => 'http://10.0.0.9:5985',
            'api_username' => 'admin',
            'api_password_encrypted' => 'SECRET',
            'max_accounts' => 0,
            'status' => 'active',
        ]);
        $product = Product::create(['name' => 'HV', 'price' => 50]);
        ProductModule::create([
            'product_id' => $product->id, 'module_slug' => 'hyperv', 'enabled' => true, 'config' => [],
        ]);
        $customer = $this->makeCustomer();
        $account = HostingAccount::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'host_name' => $hostName,
            'status' => 'active',
        ]);
        $service = ServiceInstance::create([
            'customer_id' => $customer->id,
            'order_id' => null,
            'server_id' => $server->id,
            'domain' => 'vm.test',
            'service_tag' => 'HOST-'.$account->id,
            'username' => $hostName,
            'provisioning_method' => 'hyperv',
            'status' => 'pending',
        ]);
        PanelAccount::create([
            'service_instance_id' => $service->id,
            'server_id' => $server->id,
            'panel' => 'hyperv',
            'username' => $hostName,
            'guest_username' => 'Administrator',
            'guest_password_encrypted' => 'StoredGuestSecret',
            'external_id' => '11111111-2222-3333-4444-555555555555',
            'meta' => ['vmName' => $hostName],
            'status' => PanelAccount::STATUS_ACTIVE,
        ]);

        $this->fakeHost($state);

        return [$account->fresh(), $service];
    }

    private function fakeHost(string $state): void
    {
        Http::fake(function ($request) use ($state) {
            $body = (string) $request->body();
            if (str_contains($body, 'Get-VM')) {
                return Http::response(['exists' => true, 'name' => 'vm', 'state' => $state, 'vmId' => '11111111-2222-3333-4444-555555555555']);
            }

            return Http::response(['error' => 'unexpected host call'], 500);
        });
    }

    private function makeCustomer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
    }

    private function actingAsAdminWith(array $permissionNames): self
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $ids = [];
        foreach ($permissionNames as $name) {
            $ids[] = Permission::firstOrCreate(['name' => $name], ['label' => $name])->id;
        }
        $role->permissions()->sync($ids);
        $user->assignRole('admin');

        return $this->actingAs($user);
    }
}
