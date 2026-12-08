<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

use App\Contracts\Integrations\ProvisioningResult;
use App\Models\ServiceInstance;

/**
 * Optional capability: modules that can move an existing remote account to a
 * different hosting package/plan without re-provisioning it.
 *
 * The manager type-checks a module against this interface before offering a
 * remote package change; modules that do not implement it keep their local
 * billing package only.
 */
interface PackageChanger
{
    /**
     * @param  array<string, mixed>  $config  already-decrypted module config
     */
    public function changePackage(ServiceInstance $service, string $package, array $config): ProvisioningResult;
}
