<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Integrations\Capabilities\AccountPasswordChanger;
use App\Contracts\Integrations\Capabilities\PackageChanger;
use App\Contracts\Integrations\ProvisioningResult;
use App\Models\HostingAccount;
use App\Models\Module;
use App\Models\ServiceInstance;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Modules\ModuleManager;
use Closure;
use Throwable;

/**
 * Operator-initiated panel actions (package and password changes) for an
 * existing remote account, routed to the product's primary provisioning
 * module.
 *
 * The local billing record is written by the caller; this service only talks
 * to the remote side. A service with no remote account left is "not
 * attempted" and the caller may keep its local-only behaviour. Once a remote
 * account exists, a module that cannot perform the action reports
 * `attempted: true, success: false` so the caller never stores a credential
 * the panel does not have.
 */
final class PanelAccountActions
{
    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly ModuleManager $modules,
    ) {}

    /**
     * The primary module slug stored on the account's product.
     */
    public function primarySlug(HostingAccount $account): string
    {
        $raw = (string) ($account->product?->provisioning_module ?? '');
        $parts = explode('|', trim($raw), 2);

        return strtolower(trim($parts[0]));
    }

    /**
     * @return array{attempted: bool, success: bool, message: ?string}
     */
    public function changePackage(HostingAccount $account, string $package): array
    {
        return $this->run(
            $account,
            PackageChanger::class,
            static fn (PackageChanger $driver, ServiceInstance $service, array $config): ProvisioningResult => $driver->changePackage($service, $package, $config),
        );
    }

    /**
     * @return array{attempted: bool, success: bool, message: ?string}
     */
    public function changePassword(HostingAccount $account, string $password): array
    {
        return $this->run(
            $account,
            AccountPasswordChanger::class,
            static fn (AccountPasswordChanger $driver, ServiceInstance $service, array $config): ProvisioningResult => $driver->changePassword($service, $password, $config),
        );
    }

    /**
     * @param  class-string  $interface
     * @param  Closure(object, ServiceInstance, array<string, mixed>): ProvisioningResult  $call
     * @return array{attempted: bool, success: bool, message: ?string}
     */
    private function run(HostingAccount $account, string $interface, Closure $call): array
    {
        $slug = $this->primarySlug($account);

        if ($slug === '') {
            return ['attempted' => false, 'success' => false, 'message' => 'No provisioning module is set for this product.'];
        }

        $service = $this->serviceFor($account);

        if ($service === null) {
            return ['attempted' => false, 'success' => false, 'message' => 'No Service Instance is linked to this account order.'];
        }

        $driver = $this->driver($slug);

        if ($driver === null) {
            return ['attempted' => true, 'success' => false, 'message' => "Provisioning module {$slug} is not available."];
        }

        if (! $driver instanceof $interface) {
            return ['attempted' => true, 'success' => false, 'message' => "The {$slug} module does not support that remote change."];
        }

        try {
            $config = $this->registry->decryptConfigFor($slug, $this->linkConfig($account, $slug));
            $result = $call($driver, $service, $config);
        } catch (Throwable $e) {
            return ['attempted' => true, 'success' => false, 'message' => $e->getMessage()];
        }

        if (! $result instanceof ProvisioningResult) {
            return ['attempted' => true, 'success' => false, 'message' => 'The module returned no provisioning result.'];
        }

        return ['attempted' => true, 'success' => $result->success, 'message' => $result->message];
    }

    private function serviceFor(HostingAccount $account): ?ServiceInstance
    {
        if ($account->order_id !== null) {
            $service = ServiceInstance::where('order_id', $account->order_id)->first();

            if ($service !== null) {
                return $service;
            }
        }

        return ServiceInstance::where('service_tag', 'HOST-'.$account->id)->first();
    }

    private function driver(string $slug): ?object
    {
        if ($this->registry->has($slug)) {
            return $this->registry->instanceFor($slug);
        }

        $module = $this->modules->find($slug);

        if ($module === null || $module->status !== Module::STATUS_ACTIVE) {
            return null;
        }

        return $this->modules->capabilityInstance($module, 'provisioning');
    }

    /**
     * @return array<string, mixed>
     */
    private function linkConfig(HostingAccount $account, string $slug): array
    {
        $link = $account->product?->moduleLinks()->where('module_slug', $slug)->first();

        return is_array($link?->config) ? $link->config : [];
    }
}
