<?php

declare(strict_types=1);

namespace App\Modules\Cpanel;

use App\Contracts\Integrations\AbstractPanelModule;
use App\Contracts\Integrations\Capabilities\AccountPasswordChanger;
use App\Contracts\Integrations\Capabilities\PackageChanger;
use App\Contracts\Integrations\Capabilities\PanelAccessProvider;
use App\Contracts\Integrations\PanelException;
use App\Contracts\Integrations\PanelProvisionRequest;
use App\Contracts\Integrations\ProvisioningResult;
use App\Contracts\Integrations\ServerConnectionResult;
use App\Contracts\Integrations\ServerInfoDTO;
use App\Contracts\Integrations\TestableServerModule;
use App\Models\PanelAccount;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Modules\Cpanel\Services\WhmClient;
use App\Support\Logging\AppLog;
use App\Support\PanelHost;

/**
 * cPanel/WHM provisioning module.
 *
 * Turns an order that reached `provisioning` into a real cPanel account on the
 * WHM server the order was allocated to (see App\Services\Provisioning\
 * ServerAllocator), and services the rest of the lifecycle.
 *
 * Credentials are NOT module config: they live on the Server row
 * (`api_username` + `api_key`, a WHM API token), so one installed module serves
 * a whole estate. What IS per-product is the WHM package to create the account
 * under, which is why `plan` is on the config schema.
 *
 * All the lifecycle bookkeeping lives in AbstractPanelModule; this class is
 * just the WHM API 1 calls.
 */
final class Cpanel extends AbstractPanelModule implements AccountPasswordChanger, PackageChanger, PanelAccessProvider, TestableServerModule
{
    public function configSchema(): array
    {
        return [
            'fields' => [
                ['key' => 'plan', 'label' => 'WHM package', 'type' => 'text', 'required' => false, 'default' => ''],
                ['key' => 'contact_email', 'label' => 'Contact email override', 'type' => 'text', 'required' => false, 'default' => ''],
                ['key' => 'verify_tls', 'label' => 'Verify the WHM TLS certificate', 'type' => 'checkbox', 'default' => true],
            ],
        ];
    }

    public function serverConfigSchema(): array
    {
        return [
            'fields' => [
                ['key' => 'api_url', 'label' => 'WHM URL (e.g. https://whm.example.net:2087)', 'type' => 'text', 'required' => false, 'default' => ''],
                ['key' => 'api_username', 'label' => 'WHM username (token owner, usually root)', 'type' => 'text', 'required' => true],
                ['key' => 'api_key', 'label' => 'WHM API token', 'type' => 'password', 'required' => true, 'encrypted' => true],
                ['key' => 'verify_tls', 'label' => 'Verify WHM TLS certificate', 'type' => 'checkbox', 'default' => true],
            ],
        ];
    }

    public function testConnection(Server $server): ServerConnectionResult
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $data = $this->serverClient($server)->call('version');
            $latency = (int) (microtime(true) * 1000) - $start;

            // Todo 13: error-only raw — success persists the extracted version
            // + provenance, never the raw payload.
            $version = $data['version'] ?? $data['data']['version'] ?? null;
            $version = is_scalar($version) ? (string) $version : null;

            return ServerConnectionResult::ok(
                message: 'Connected to WHM',
                latencyMs: $latency,
                meta: self::capMeta(array_merge(
                    ['version' => $version],
                    self::successProvenance('version', $version),
                )),
            );
        } catch (PanelException $e) {
            $latency = (int) (microtime(true) * 1000) - $start;

            return ServerConnectionResult::fail($e->getMessage(), $latency, self::errorMeta($e->getMessage()));
        }
    }

    public function getServerInfo(Server $server): ServerInfoDTO
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $versionData = $this->serverClient($server)->call('version');
            $version = (string) ($versionData['version'] ?? $versionData['data']['version'] ?? '');

            $totalAccounts = 0;

            try {
                $acctData = $this->serverClient($server)->call('listaccts');
                // listaccts returns {data: {acct: [...]}} or {acct: [...]}
                $accts = $acctData['acct'] ?? $acctData['data']['acct'] ?? $acctData['data'] ?? [];
                if (is_array($accts)) {
                    $totalAccounts = is_array($accts) && array_is_list($accts) ? count($accts) : 0;
                }
            } catch (PanelException $e) {
                // Non-fatal: version succeeded, account count optional
                AppLog::provisioning()->debug('cPanel account count probe failed in getServerInfo', ['error' => $e->getMessage()]);
            }

            $latency = (int) (microtime(true) * 1000) - $start;

            // Todo 13: error-only raw — totals ride the DTO top level;
            // account-list raws never persist on success.
            $origin = trim((string) ($server->api_url ?: $server->ip_address));

            return new ServerInfoDTO(
                hostname: (string) ($server->api_url ?: $server->ip_address),
                version: $version,
                ipAddress: (string) $server->ip_address,
                totalAccounts: $totalAccounts,
                latencyMs: $latency,
                meta: self::successProvenance(
                    'version+listaccts',
                    $version !== '' ? $version : null,
                    $origin !== '' ? $origin : null,
                ),
            );
        } catch (PanelException $e) {
            $latency = (int) (microtime(true) * 1000) - $start;

            return new ServerInfoDTO(
                hostname: (string) ($server->api_url ?: $server->ip_address),
                version: '',
                ipAddress: (string) $server->ip_address,
                totalAccounts: 0,
                latencyMs: $latency,
                meta: self::errorMeta($e->getMessage()),
            );
        }
    }

    public function changePackage(ServiceInstance $service, string $package, array $config): ProvisioningResult
    {
        $package = trim($package);

        if ($package === '') {
            return ProvisioningResult::fail('No package name was supplied for the remote cPanel change.');
        }

        [$account, $server, $error] = $this->remoteTarget($service);

        if ($error !== null) {
            return ProvisioningResult::fail($error);
        }

        try {
            $this->serverClient($server)->call('changepackage', [
                'user' => $account->username,
                'package' => $package,
            ]);
        } catch (PanelException $e) {
            return ProvisioningResult::fail($e->getMessage());
        }

        $account->update(['plan' => $package]);

        return ProvisioningResult::ok('WHM package changed to '.$package, [
            'username' => $account->username,
            'package' => $package,
        ]);
    }

    public function changePassword(ServiceInstance $service, string $password, array $config): ProvisioningResult
    {
        if (trim($password) === '') {
            return ProvisioningResult::fail('No password was supplied for the remote cPanel change.');
        }

        [$account, $server, $error] = $this->remoteTarget($service);

        if ($error !== null) {
            return ProvisioningResult::fail($error);
        }

        try {
            $this->serverClient($server)->call('passwd', [
                'user' => $account->username,
                'password' => $password,
            ]);
        } catch (PanelException $e) {
            return ProvisioningResult::fail($e->getMessage());
        }

        $account->update(['password_encrypted' => $password]);

        return ProvisioningResult::ok('WHM password changed for '.$account->username, [
            'username' => $account->username,
        ]);
    }

    public function panelLabel(): string
    {
        return 'WHM';
    }

    public function panelUrl(Server $server): ?string
    {
        $host = PanelHost::name($server->api_url, $server->ip_address);

        return $host === '' ? null : 'https://'.$host.':2087';
    }

    /**
     * The recorded panel account and the server that owns it, or the reason
     * the remote call cannot be made.
     *
     * @return array{0: ?PanelAccount, 1: ?Server, 2: ?string}
     */
    private function remoteTarget(ServiceInstance $service): array
    {
        $account = $this->accountFor($service);

        if ($account === null) {
            return [null, null, 'No cPanel account is recorded for this service.'];
        }

        $server = $account->server ?? $service->server;

        if ($server === null) {
            return [$account, null, 'No server is allocated to this service.'];
        }

        if (! WhmClient::isConfigured($server)) {
            return [$account, $server, sprintf('Server "%s" is not configured for cPanel (set api_username and api_key).', $server->name)];
        }

        return [$account, $server, null];
    }

    protected function panel(): string
    {
        return 'cpanel';
    }

    protected function serverIsConfigured(?Server $server): bool
    {
        return WhmClient::isConfigured($server);
    }

    protected function credentialHint(): string
    {
        return 'set api_username and api_key (a WHM API token) on the server';
    }

    protected function createRemote(PanelProvisionRequest $request): array
    {
        $params = [
            'username' => $request->username,
            'domain' => $request->domain,
            'password' => $request->password,
            'contactemail' => $request->contactEmail,
        ];

        if ($request->plan !== '') {
            // Omitted entirely when blank so WHM applies its own default
            // package rather than failing on an empty plan name.
            $params['plan'] = $request->plan;
        }

        $data = $this->client($request->server, $request->config)->call('createacct', $params);

        return array_filter([
            'external_id' => $request->username,
            'ip' => $data['ip'] ?? null,
            'nameservers' => $data['nameserver'] ?? null,
        ], static fn ($v) => $v !== null);
    }

    protected function suspendRemote(PanelAccount $account, Server $server, array $config): void
    {
        $this->client($server, $config)->call('suspendacct', [
            'user' => $account->username,
            'reason' => (string) ($account->serviceInstance?->suspension_reason ?: 'Suspended by billing'),
        ]);
    }

    protected function unsuspendRemote(PanelAccount $account, Server $server, array $config): void
    {
        $this->client($server, $config)->call('unsuspendacct', ['user' => $account->username]);
    }

    protected function terminateRemote(PanelAccount $account, Server $server, array $config): void
    {
        // keepdns=0: release the DNS zone with the account, matching what the
        // order lifecycle means by "terminated".
        $this->client($server, $config)->call('removeacct', [
            'user' => $account->username,
            'keepdns' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function client(Server $server, array $config): WhmClient
    {
        return new WhmClient(
            $server,
            // Default to verifying: an estate with self-signed WHM certs opts
            // out per product rather than the module shipping insecure.
            verifyTls: filter_var($config['verify_tls'] ?? true, FILTER_VALIDATE_BOOL),
        );
    }

    private function serverClient(Server $server): WhmClient
    {
        return new WhmClient($server, verifyTls: true);
    }
}
