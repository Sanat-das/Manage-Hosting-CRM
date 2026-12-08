<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Integrations\Capabilities\ConsoleProvider;
use App\Contracts\Integrations\Capabilities\GuestPasswordReset;
use App\Contracts\Integrations\Capabilities\PanelAccessProvider;
use App\Contracts\Integrations\Capabilities\ProvisioningModule;
use App\Contracts\Integrations\Capabilities\Restartable;
use App\Contracts\Integrations\Capabilities\VmStatusProvider;
use App\Models\HostingAccount;
use App\Models\Module;
use App\Models\ServiceInstance;
use App\Modules\Proxmox\Services\ProxmoxClient;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Modules\ModuleManager;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Single source of UI capability truth for the Hosting "Service controls" panel.
 *
 * The descriptor never runs a module action, never creates a model and never
 * throws: every resolution or presenter failure degrades to a closed shape the
 * partial can render as an honest empty state. capabilities() resolves the
 * driver by declared interface, using the same builtin -> plugin -> compute
 * precedence as Admin\HostingController::show().
 */
final class ServiceControlsDescriptor
{
    /**
     * Frozen machine verb metadata. Danger-zone verbs deliberately have no
     * entry here: they run through admin.hosting.service-* only.
     *
     * @var array<string, array{label: string, tone: string, route: string, method: string, confirm: bool}>
     */
    private const MACHINE_VERBS = [
        'create' => ['label' => 'Create VM', 'tone' => 'success', 'route' => 'admin.hosting.module-action', 'method' => 'POST', 'confirm' => false],
        'start' => ['label' => 'Start VM', 'tone' => 'primary', 'route' => 'admin.hosting.module-action', 'method' => 'POST', 'confirm' => false],
        'stop' => ['label' => 'Stop VM', 'tone' => 'warning', 'route' => 'admin.hosting.module-action', 'method' => 'POST', 'confirm' => false],
        'restart' => ['label' => 'Restart VM', 'tone' => 'warning', 'route' => 'admin.hosting.module-action', 'method' => 'POST', 'confirm' => true],
        'delete' => ['label' => 'Delete VM', 'tone' => 'danger', 'route' => 'admin.hosting.module-action', 'method' => 'POST', 'confirm' => true],
        'reset_password' => ['label' => 'Reset password', 'tone' => 'secondary', 'route' => 'admin.hosting.reset-vm-password', 'method' => 'POST', 'confirm' => false],
        'credentials' => ['label' => 'Credentials', 'tone' => 'secondary', 'route' => 'admin.hosting.vm-credentials', 'method' => 'GET', 'confirm' => false],
    ];

    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly ModuleManager $modules,
        private readonly VmStatusPresenter $presenter,
    ) {}

    /**
     * The exact panel descriptor. Read-only: a GET must never create a model.
     *
     * @return array{
     *   slug: string,
     *   name: string,
     *   hasModule: bool,
     *   state: array{
     *     service: ?array{id: int, status: string, provision_status: string, server_name: ?string},
     *     account: array{status: string},
     *     vm: array{exists: ?bool, state: ?string, label: string, vm_id: ?string, probe_error: ?string},
     *     action: ?array{running: bool, stage_label: ?string, progress: int, elapsed: int, status: ?string, message: ?string, error: ?string},
     *     notice: array{severity: ?string, text: ?string},
     *     credentials: array{stored: bool, username: string}
     *   },
     *   machine: array{
     *     enabled: list<array{verb: string, label: string, tone: string, route: string, method: string, confirm: bool, reason: ?string, fields: array<string, mixed>}>,
     *     unavailable: list<array{verb: string, label: string, tone: string, route: string, method: string, confirm: bool, reason: ?string, fields: array<string, mixed>}>,
     *     templates: list<array{id: string, label: string}>,
     *     template_key: string,
     *     template_label: string,
     *     default_template: ?string,
     *     start_after_create_default: bool
     *   },
     *   account_settings: array{activate: bool, suspend: bool, unsuspend: bool, change_package: bool, change_password: bool, restore: bool, reasons: array<string, string>},
     *   danger: array{provision: bool, suspend: bool, unsuspend: bool, terminate: bool, reasons: array<string, string>},
     *   tools: array{console: array{available: bool, route: ?string, reason: ?string}, credentials: array{stored: bool, username: string}, reset_password: bool, panel: array{available: bool, url: ?string, label: string, reason: ?string}},
     *   capabilities: array{provisioning: bool, restart: bool, password_reset: bool, vm_state: bool, templates: bool, console: bool}
     * }
     */
    public function describe(HostingAccount $account, ?ServiceInstance $service): array
    {
        $capabilities = $this->resolveCapabilities($account);

        try {
            $status = $this->presenter->build($account);
            $noticeText = $this->nullableString($status['notice']['text'] ?? null);

            if ($noticeText !== null
                && ! $capabilities['supports']['recordedVmState']
                && str_contains($noticeText, 'No VM exists on the host yet')) {
                $noticeText = 'This service does not have a virtual machine.';
            }

            $credentials = $this->credentialsFromStatus($status, $capabilities['slug']);
            $console = $this->consoleAvailability($capabilities['console'], $account, $capabilities['slug'], $status);
            $panel = $this->panelTools($capabilities['driver'], $account);
            $templates = $this->templateData($account, $capabilities['slug']);
            [$machineEnabled, $machineUnavailable] = $this->machineVerbs($capabilities, $status, $templates);

            return [
                'slug' => $capabilities['slug'],
                'name' => $capabilities['name'],
                'hasModule' => $capabilities['provisioning'],
                'state' => [
                    'service' => $this->serviceState($service),
                    'account' => ['status' => (string) ($status['account']['status'] ?? $account->status)],
                    'vm' => $this->vmState($status),
                    'action' => $this->actionState($status['action'] ?? null),
                    'notice' => [
                        'severity' => $this->nullableString($status['notice']['severity'] ?? null),
                        'text' => $noticeText,
                    ],
                    'credentials' => $credentials,
                ],
                'machine' => [
                    'enabled' => $machineEnabled,
                    'unavailable' => $machineUnavailable,
                    'templates' => $templates['options'],
                    'template_key' => $templates['key'],
                    'template_label' => $templates['label'],
                    'default_template' => $templates['default'],
                    'start_after_create_default' => $templates['start_after_create'],
                ],
                'account_settings' => $this->accountSettings($account),
                'danger' => $this->dangerZone($account, $service, $capabilities),
                'tools' => [
                    'console' => $console,
                    'credentials' => $credentials,
                    'reset_password' => $capabilities['verbs']['reset_password'],
                    'panel' => $panel,
                ],
                'capabilities' => [
                    'provisioning' => $capabilities['provisioning'],
                    'restart' => $capabilities['verbs']['restart'],
                    'password_reset' => $capabilities['verbs']['reset_password'],
                    'vm_state' => $capabilities['supports']['recordedVmState'],
                    'templates' => $capabilities['provisioning'] && ComputeTemplateCatalog::supports($capabilities['slug']),
                    'console' => $console['available'],
                ],
            ];
        } catch (Throwable) {
            return $this->emptyDescriptor($capabilities['slug'], $capabilities['name']);
        }
    }

    /**
     * The ONLY UI-facing capability probe. Builtins are resolved through the
     * registry, plugins through ModuleManager, compute through ComputeDriver —
     * the same precedence as HostingController::show(). Capabilities come from
     * declared interfaces; consoleRoute() is the only driver method consulted,
     * and any failure degrades to emptyCapabilities().
     *
     * @return array{
     *   slug: string, name: string, provisioning: bool,
     *   verbs: array<string, bool>, supports: array<string, bool>,
     *   reasons: array<string, string>,
     *   console: array{available: bool, route: ?string, reason: ?string},
     *   driver: ?object
     * }
     */
    private function capabilities(string $slug): array
    {
        $slug = strtolower(trim($slug));

        if ($slug === '') {
            return $this->emptyCapabilities('', '');
        }

        try {
            $name = $this->registry->nameFor($slug);
            $driver = null;

            if ($this->registry->has($slug)) {
                $candidate = $this->registry->instanceFor($slug);

                if ($candidate !== null && $candidate instanceof ProvisioningModule) {
                    $driver = $candidate;
                }
            } else {
                $module = $this->modules->find($slug);

                if ($module !== null && $module->status === Module::STATUS_ACTIVE) {
                    $candidate = $this->modules->capabilityInstance($module, 'provisioning');

                    if ($candidate !== null && $candidate instanceof ProvisioningModule) {
                        $driver = $candidate;
                        $name = (string) ($module->name ?? $name);
                    }
                }
            }

            if ($driver === null) {
                $candidate = ComputeDriver::resolve($slug);

                if ($candidate !== null && $candidate instanceof ProvisioningModule) {
                    $driver = $candidate;
                }
            }

            if ($driver === null) {
                return $this->emptyCapabilities($slug, $name);
            }

            $supports = [
                'provision' => $driver instanceof ProvisioningModule,
                'suspend' => $driver instanceof ProvisioningModule,
                'unsuspend' => $driver instanceof ProvisioningModule,
                'terminate' => $driver instanceof ProvisioningModule,
                'restart' => $driver instanceof Restartable,
                'resetGuestAdminPassword' => $driver instanceof GuestPasswordReset,
                'recordedVmState' => $driver instanceof VmStatusProvider,
            ];

            $hasCompute = $supports['recordedVmState'];
            $verbs = [
                'create' => $supports['provision'] && ComputeTemplateCatalog::supports($slug),
                'start' => $hasCompute,
                'stop' => $hasCompute,
                'restart' => $supports['restart'],
                'delete' => $hasCompute,
                'reset_password' => $supports['resetGuestAdminPassword'],
                'credentials' => $hasCompute,
            ];

            $reasons = [];

            foreach ($verbs as $verb => $supported) {
                if ($supported) {
                    continue;
                }

                $reasons[$verb] = match ($verb) {
                    'restart' => 'This module does not declare restart.',
                    'reset_password' => 'This module does not declare guest password reset.',
                    'create' => 'This module does not declare VM provisioning.',
                    default => 'This module does not declare a VM status provider.',
                };
            }

            return [
                'slug' => $slug,
                'name' => $name,
                'provisioning' => $supports['provision'],
                'verbs' => $verbs,
                'supports' => $supports,
                'reasons' => $reasons,
                'console' => $this->consoleRoute($slug, $driver),
                'driver' => $driver,
            ];
        } catch (Throwable) {
            return $this->emptyCapabilities($slug, $this->registryName($slug));
        }
    }

    /**
     * @return array{
     *   slug: string, name: string, provisioning: bool,
     *   verbs: array<string, bool>, supports: array<string, bool>,
     *   reasons: array<string, string>,
     *   console: array{available: bool, route: ?string, reason: ?string},
     *   driver: ?object
     * }
     */
    private function emptyCapabilities(string $slug, string $name): array
    {
        return [
            'slug' => $slug,
            'name' => $name,
            'provisioning' => false,
            'driver' => null,
            'verbs' => [
                'create' => false, 'start' => false, 'stop' => false, 'restart' => false,
                'delete' => false, 'reset_password' => false, 'credentials' => false,
            ],
            'supports' => [
                'provision' => false, 'suspend' => false, 'unsuspend' => false, 'terminate' => false,
                'restart' => false, 'resetGuestAdminPassword' => false, 'recordedVmState' => false,
            ],
            'reasons' => [],
            'console' => ['available' => false, 'route' => null, 'reason' => 'The VM console is unavailable — the rdp-console module is not active.'],
        ];
    }

    /**
     * The browser entry point into the control panel that owns this account.
     *
     * @return array{available: bool, url: ?string, label: string, reason: ?string}
     */
    private function panelTools(?object $driver, HostingAccount $account): array
    {
        $label = $driver instanceof PanelAccessProvider ? $driver->panelLabel() : 'Panel';

        if (! $driver instanceof PanelAccessProvider) {
            return ['available' => false, 'url' => null, 'label' => $label, 'reason' => 'This module does not expose a control panel.'];
        }

        $server = $account->server;

        if ($server === null) {
            return ['available' => false, 'url' => null, 'label' => $label, 'reason' => 'No server is assigned to this service.'];
        }

        $url = $driver->panelUrl($server);

        return [
            'available' => $url !== null && $url !== '',
            'url' => $url,
            'label' => $label,
            'reason' => $url === null ? 'The panel URL could not be built from the server address.' : null,
        ];
    }

    /**
     * @return array{available: bool, route: ?string, reason: ?string}
     */
    private function consoleRoute(string $slug, ?object $driver): array
    {
        $route = $driver instanceof ConsoleProvider
            ? $driver->consoleRoute()
            : match ($slug) {
                'hyperv' => 'admin.rdp-console.vmConsole',
                'proxmox' => 'admin.rdp-console.pveConsole',
                default => null,
            };

        if ($route === null || ! $this->hasRouteName($route)) {
            return ['available' => false, 'route' => null, 'reason' => 'The VM console is unavailable — the rdp-console module is not active.'];
        }

        if ($slug === 'proxmox' && strlen(trim((string) config('rdp-console.secret'))) < 16) {
            return ['available' => false, 'route' => $route, 'reason' => 'The console gateway is not configured — set GUACAMOLE_SECRET.'];
        }

        return ['available' => true, 'route' => $route, 'reason' => null];
    }

    /**
     * Route::has() reads the name lookup table, which a route named after its
     * registration (the rdp-console module's own pattern) does not populate.
     * The collection scan keeps the guard honest for both registration styles.
     */
    private function hasRouteName(string $route): bool
    {
        if (Route::has($route)) {
            return true;
        }

        foreach (Route::getRoutes() as $candidate) {
            if ($candidate->getName() === $route) {
                return true;
            }
        }

        return false;
    }

    /**
     * Route/config-level console gate finished with the presenter's live VM
     * identity. The token endpoint re-resolves everything server-side.
     *
     * @param  array{available: bool, route: ?string, reason: ?string}  $base
     * @param  array<string, mixed>  $status
     * @return array{available: bool, route: ?string, reason: ?string}
     */
    private function consoleAvailability(array $base, HostingAccount $account, string $slug, array $status): array
    {
        if (! $base['available'] || $base['route'] === null) {
            return $base;
        }

        try {
            $server = $account->server;

            if ($slug === 'hyperv') {
                $configured = $server !== null
                    && trim((string) $server->api_url) !== ''
                    && trim((string) $server->api_username) !== ''
                    && trim((string) $server->getRawOriginal('api_password_encrypted')) !== '';

                if (! $configured) {
                    return ['available' => false, 'route' => $base['route'], 'reason' => 'No Hyper-V host administrator credentials are configured for this service.'];
                }
            } elseif ($slug === 'proxmox' && ! ProxmoxClient::isConfigured($server)) {
                return ['available' => false, 'route' => $base['route'], 'reason' => 'No Proxmox server credentials are configured for this service.'];
            }

            $vmId = trim((string) ($status['vm']['vmId'] ?? ''));

            if ($vmId === '') {
                $reason = match (true) {
                    ($status['vm']['exists'] ?? null) === false => 'No VM exists on the host yet — create one first.',
                    trim((string) ($status['vm']['probe_error'] ?? '')) !== '' => 'Live VM state is unavailable — re-check the host with Retry.',
                    $slug === 'proxmox' => 'No VM ID is recorded for this VM yet.',
                    default => 'No VM GUID is recorded for this VM yet.',
                };

                return ['available' => false, 'route' => $base['route'], 'reason' => $reason];
            }

            if (($status['action']['running'] ?? false) === true) {
                return ['available' => false, 'route' => $base['route'], 'reason' => 'An action is already running — please wait.'];
            }

            return $base;
        } catch (Throwable) {
            return ['available' => false, 'route' => $base['route'], 'reason' => 'The VM console is unavailable — the console gateway could not be checked.'];
        }
    }

    /**
     * The account's effective driver candidates: the module the product was
     * sold with first, then its enabled links, then the server's own type as a
     * last resort. A shared-hosting account that happens to sit on a compute
     * server must not inherit that server's VM tools. Lookup only, never
     * creates.
     *
     * @return list<string>
     */
    private function candidateSlugs(HostingAccount $account): array
    {
        $slugs = [strtolower(trim((string) ($account->product?->provisioning_module ?? '')))];

        try {
            $links = $account->product?->relationLoaded('moduleLinks')
                ? $account->product->moduleLinks
                : $account->product?->moduleLinks()->get();

            foreach ($links ?? [] as $link) {
                if ((bool) ($link->enabled ?? false)) {
                    $slugs[] = strtolower(trim((string) ($link->module_slug ?? '')));
                }
            }
        } catch (Throwable) {
            // The explicit candidates still apply.
        }

        $slugs[] = strtolower(trim((string) ($account->server?->server_type ?? '')));

        return array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));
    }

    /**
     * @return array{
     *   slug: string, name: string, provisioning: bool,
     *   verbs: array<string, bool>, supports: array<string, bool>,
     *   reasons: array<string, string>,
     *   console: array{available: bool, route: ?string, reason: ?string}
     * }
     */
    private function resolveCapabilities(HostingAccount $account): array
    {
        $candidates = $this->candidateSlugs($account);
        $capabilities = $this->capabilities($candidates[0] ?? '');

        foreach (array_slice($candidates, 1) as $candidate) {
            if ($capabilities['provisioning']) {
                break;
            }

            $capabilities = $this->capabilities($candidate);
        }

        return $capabilities;
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array{stored: bool, username: string}
     */
    private function credentialsFromStatus(array $status, string $slug): array
    {
        $username = trim((string) ($status['credentials']['username'] ?? ''));

        if ($username === '') {
            $username = $slug === 'hyperv' ? 'Administrator' : 'root';
        }

        return [
            'stored' => (bool) ($status['credentials']['stored'] ?? false),
            'username' => $username,
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array{exists: ?bool, state: ?string, label: string, vm_id: ?string, probe_error: ?string}
     */
    private function vmState(array $status): array
    {
        $vm = is_array($status['vm'] ?? null) ? $status['vm'] : [];
        $exists = $vm['exists'] ?? null;
        $rawState = $this->nullableString($vm['state'] ?? null);
        $probeError = $this->nullableString($vm['probe_error'] ?? null);

        $label = 'Unknown';

        if ($exists === false) {
            $label = 'Not created';
        } elseif ($rawState !== null && $rawState !== '') {
            $low = strtolower(trim($rawState));
            $label = match (true) {
                $low === 'running' => 'Running',
                $low === 'off' || $low === 'stopped' => 'Off',
                $low === 'saved' => 'Saved',
                default => $rawState,
            };
        }

        $vmId = $this->nullableString($vm['vmId'] ?? null);

        return [
            'exists' => $exists === null ? null : (bool) $exists,
            'state' => $rawState,
            'label' => $label,
            'vm_id' => $vmId === '' ? null : $vmId,
            'probe_error' => $probeError,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $action
     * @return array{running: bool, stage_label: ?string, progress: int, elapsed: int, status: ?string, message: ?string, error: ?string}
     */
    private function actionState(?array $action): array
    {
        return [
            'running' => (bool) ($action['running'] ?? false),
            'stage_label' => $this->nullableString($action['stage_label'] ?? null),
            'progress' => (int) ($action['progress'] ?? 0),
            'elapsed' => (int) ($action['elapsed'] ?? 0),
            'status' => $this->nullableString($action['status'] ?? null),
            'message' => $this->nullableString($action['message'] ?? null),
            'error' => $this->nullableString($action['error'] ?? null),
        ];
    }

    /**
     * @return ?array{id: int, status: string, provision_status: string, server_name: ?string}
     */
    private function serviceState(?ServiceInstance $service): ?array
    {
        if ($service === null) {
            return null;
        }

        return [
            'id' => (int) $service->id,
            'status' => (string) $service->status,
            'provision_status' => (string) $service->provision_status,
            'server_name' => $this->nullableString($service->server?->name),
        ];
    }

    /**
     * Template catalog values from the server and the product's decrypted
     * module config. A lookup failure leaves the panel template-free.
     *
     * @return array{options: list<array{id: string, label: string}>, key: string, label: string, default: ?string, start_after_create: bool}
     */
    private function templateData(HostingAccount $account, string $slug): array
    {
        $key = (string) (ComputeTemplateCatalog::templateKey($slug) ?? '');
        $label = ComputeTemplateCatalog::templateLabel($slug);
        $result = ['options' => [], 'key' => $key, 'label' => $label, 'default' => null, 'start_after_create' => true];

        if (! ComputeTemplateCatalog::supports($slug) || $account->server === null) {
            return $result;
        }

        try {
            $decrypted = $this->registry->decryptConfigFor($slug, []);
            $link = $account->product?->moduleLinks()->where('module_slug', $slug)->first();

            if ($link !== null) {
                $decrypted = $this->registry->decryptConfigFor($slug, is_array($link->config) ? $link->config : []);
            }

            $allowed = ComputeTemplateCatalog::sanitizeAllowed(
                $slug,
                is_array($decrypted['allowed_templates'] ?? null) ? $decrypted['allowed_templates'] : [],
            );
            $options = ComputeTemplateCatalog::options($account->server, $slug, $allowed);
            $templates = array_map(
                static fn (array $option): array => [
                    'id' => (string) $option['id'],
                    'label' => (string) $option['label'],
                ],
                $options,
            );

            $ids = array_column($templates, 'id');
            $configured = ComputeTemplateCatalog::default($account->server, $slug);
            $default = $configured !== null && in_array($configured, $ids, true) ? $configured : ($ids[0] ?? null);

            return [
                'options' => array_values($templates),
                'key' => $key,
                'label' => $label,
                'default' => $default,
                'start_after_create' => ! array_key_exists('start_after_create', $decrypted) || (bool) $decrypted['start_after_create'],
            ];
        } catch (Throwable) {
            return $result;
        }
    }

    /**
     * Split the frozen machine verbs by driver capability first, then by the
     * presenter's can/reasons matrix. Capability refusals keep their exact
     * copy; state refusals pass the presenter's reason through verbatim.
     *
     * @param  array{
     *   slug: string, name: string, provisioning: bool,
     *   verbs: array<string, bool>, supports: array<string, bool>,
     *   reasons: array<string, string>,
     *   console: array{available: bool, route: ?string, reason: ?string}
     * }  $capabilities
     * @param  array<string, mixed>  $status
     * @param  array{options: list<array{id: string, label: string}>, key: string, label: string, default: ?string, start_after_create: bool}  $templates
     * @return array{0: list<array{verb: string, label: string, tone: string, route: string, method: string, confirm: bool, reason: ?string, fields: array<string, mixed>}>, 1: list<array{verb: string, label: string, tone: string, route: string, method: string, confirm: bool, reason: ?string, fields: array<string, mixed>}>}
     */
    private function machineVerbs(array $capabilities, array $status, array $templates): array
    {
        $enabled = [];
        $unavailable = [];

        if (! $capabilities['provisioning']) {
            return [$enabled, $unavailable];
        }
        $can = is_array($status['can'] ?? null) ? $status['can'] : [];
        $reasons = is_array($status['reasons'] ?? null) ? $status['reasons'] : [];
        $username = $this->credentialsFromStatus($status, $capabilities['slug'])['username'];

        foreach (self::MACHINE_VERBS as $verb => $metadata) {
            $supported = (bool) ($capabilities['verbs'][$verb] ?? false);
            $allowed = $verb === 'credentials'
                ? (bool) ($status['credentials']['stored'] ?? false)
                : (bool) ($can[$verb] ?? false);
            $reason = null;

            if (! $supported) {
                $reason = $capabilities['reasons'][$verb] ?? 'This module does not support this action.';
            } elseif (! $allowed) {
                $reason = trim((string) ($reasons[$verb] ?? ''));

                if ($reason === '') {
                    $reason = $verb === 'credentials'
                        ? 'No credentials are stored for this VM.'
                        : 'This action is not available for the current VM state.';
                }
            }

            $entry = [
                'verb' => $verb,
                'label' => $metadata['label'],
                'tone' => $metadata['tone'],
                'route' => $metadata['route'],
                'method' => $metadata['method'],
                'confirm' => $metadata['confirm'],
                'reason' => $reason,
                'fields' => $this->verbFields($verb, $capabilities['slug'], $templates, $username),
            ];

            if ($reason === null) {
                $enabled[] = $entry;
            } else {
                $unavailable[] = $entry;
            }
        }

        // A VM state that could not be verified is the one case where a
        // read-only re-check helps: re-probe the host instead of leaving every
        // action silently disabled behind a stale error.
        if ($this->shouldOfferRetry($status)) {
            $enabled[] = [
                'verb' => 'retry',
                'label' => 'Re-check VM status',
                'tone' => 'secondary',
                'route' => 'admin.hosting.vm-status',
                'method' => 'GET',
                'confirm' => false,
                'reason' => null,
                'fields' => ['refresh' => true],
            ];
        }

        return [$enabled, $unavailable];
    }

    /**
     * A re-check is only meaningful when the host state is genuinely in doubt:
     * the probe failed, or the presenter's notice says the state could not be
     * verified. A verified running/off VM (or a known absence) needs no retry.
     *
     * @param  array<string, mixed>  $status
     */
    private function shouldOfferRetry(array $status): bool
    {
        if ($this->nullableString($status['vm']['probe_error'] ?? null) !== null) {
            return true;
        }

        $noticeText = $this->nullableString($status['notice']['text'] ?? null);

        return $noticeText !== null
            && (str_contains($noticeText, 'Could not verify the VM on the host')
                || str_contains($noticeText, 'The VM state is unknown'));
    }

    /**
     * @return array<string, mixed>
     */
    private function verbFields(string $verb, string $slug, array $templates, string $username): array
    {
        if ($verb === 'credentials') {
            return [];
        }

        if ($verb === 'reset_password') {
            return ['username' => $username];
        }

        $fields = ['module_slug' => $slug, 'action' => $verb];

        if ($verb === 'create') {
            $fields['template'] = $templates['default'];
            $fields['template_key'] = $templates['key'];
            $fields['start_after_create'] = $templates['start_after_create'];
            $fields['guest_username'] = $username;
        }

        if ($verb === 'delete') {
            $fields['delete_vhd'] = true;
        }

        return $fields;
    }

    /**
     * Account-level forms: status-only gates, unchanged from edit.blade.php.
     *
     * @return array{activate: bool, suspend: bool, unsuspend: bool, change_package: bool, change_password: bool, restore: bool, reasons: array<string, string>}
     */
    private function accountSettings(HostingAccount $account): array
    {
        $status = (string) $account->status;

        return [
            'activate' => $status === 'pending',
            'suspend' => $status === 'active',
            'unsuspend' => $status === 'suspended',
            'change_package' => in_array($status, ['active', 'suspended'], true),
            'change_password' => $status !== 'terminated',
            'restore' => $status === 'terminated',
            'reasons' => [
                'activate' => 'Activate is only available while the account is pending.',
                'suspend' => 'Account suspend is only available while the account is active.',
                'unsuspend' => 'Reactivate is only available while the account is suspended.',
                'change_package' => 'Change package is only available while the account is active or suspended.',
                'change_password' => 'Change password is not available for a terminated account.',
                'restore' => 'Restore is only available while the account is terminated.',
            ],
        ];
    }

    /**
     * ServiceInstance verbs stay exclusively in the danger zone and go through
     * admin.hosting.service-*; no raw module-action suspend/terminate here.
     *
     * @param  array{
     *   slug: string, name: string, provisioning: bool,
     *   verbs: array<string, bool>, supports: array<string, bool>,
     *   reasons: array<string, string>,
     *   console: array{available: bool, route: ?string, reason: ?string}
     * }  $capabilities
     * @return array{provision: bool, suspend: bool, unsuspend: bool, terminate: bool, reasons: array<string, string>}
     */
    private function dangerZone(HostingAccount $account, ?ServiceInstance $service, array $capabilities): array
    {
        $noModule = 'No provisioning module is enabled for this service.';
        $noService = 'No linked Service Instance — lifecycle controls are unavailable.';
        $reasons = [
            'provision' => $noService,
            'suspend' => $noService,
            'unsuspend' => $noService,
            'terminate' => $noService,
        ];

        if ($service === null) {
            return ['provision' => false, 'suspend' => false, 'unsuspend' => false, 'terminate' => false, 'reasons' => $reasons];
        }

        if (! $capabilities['provisioning']) {
            return ['provision' => false, 'suspend' => false, 'unsuspend' => false, 'terminate' => false, 'reasons' => array_fill_keys(array_keys($reasons), $noModule)];
        }

        $serviceStatus = (string) $service->status;
        $provisionStatus = (string) $service->provision_status;

        return [
            'provision' => $capabilities['supports']['provision'] && (in_array($provisionStatus, ['failed', 'pending'], true) || $serviceStatus === 'pending'),
            'suspend' => $capabilities['supports']['suspend'] && $serviceStatus === 'active',
            'unsuspend' => $capabilities['supports']['unsuspend'] && $serviceStatus === 'suspended',
            'terminate' => $capabilities['supports']['terminate'] && $serviceStatus !== 'terminated',
            'reasons' => [
                'provision' => 'Retry provisioning is only available while provisioning is pending or failed.',
                'suspend' => 'Suspend service is only available while the service is active.',
                'unsuspend' => 'Reactivate service is only available while the service is suspended.',
                'terminate' => 'Terminate service is not available for a terminated service.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDescriptor(string $slug, string $name): array
    {
        return [
            'slug' => $slug,
            'name' => $name,
            'hasModule' => false,
            'state' => [
                'service' => null,
                'account' => ['status' => ''],
                'vm' => ['exists' => null, 'state' => null, 'label' => 'Unknown', 'vm_id' => null, 'probe_error' => null],
                'action' => null,
                'notice' => ['severity' => null, 'text' => null],
                'credentials' => ['stored' => false, 'username' => 'root'],
            ],
            'machine' => [
                'enabled' => [],
                'unavailable' => [],
                'templates' => [],
                'template_key' => '',
                'template_label' => 'Template',
                'default_template' => null,
                'start_after_create_default' => true,
            ],
            'account_settings' => [
                'activate' => false, 'suspend' => false, 'unsuspend' => false,
                'change_package' => false, 'change_password' => false, 'restore' => false, 'reasons' => [],
            ],
            'danger' => [
                'provision' => false, 'suspend' => false, 'unsuspend' => false,
                'terminate' => false, 'reasons' => [],
            ],
            'tools' => [
                'console' => ['available' => false, 'route' => null, 'reason' => 'The VM console is unavailable — the rdp-console module is not active.'],
                'credentials' => ['stored' => false, 'username' => 'root'],
                'reset_password' => false,
                'panel' => ['available' => false, 'url' => null, 'label' => 'Panel', 'reason' => 'No provisioning module is available.'],
            ],
            'capabilities' => [
                'provisioning' => false, 'restart' => false, 'password_reset' => false,
                'vm_state' => false, 'templates' => false, 'console' => false,
            ],
        ];
    }

    private function registryName(string $slug): string
    {
        try {
            return $this->registry->nameFor($slug);
        } catch (Throwable) {
            return $slug;
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
