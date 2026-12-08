<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

use App\Contracts\Integrations\ProvisioningResult;
use App\Models\ServiceInstance;

/**
 * Optional capability: modules that can gracefully reboot the VM or VPS
 * behind a service instance.
 *
 * The manager type-checks a module against this interface before routing a
 * restart call to it; modules that do not implement it are treated as unable
 * to restart. $config is the ALREADY-DECRYPTED integration config, passed
 * through by the manager.
 */
interface Restartable
{
    /** Gracefully reboot the resource represented by the service instance. */
    public function restart(ServiceInstance $service, array $config): ProvisioningResult;
}
