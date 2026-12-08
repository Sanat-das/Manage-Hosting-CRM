<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

use App\Contracts\Integrations\ProvisioningResult;
use App\Models\ServiceInstance;

/**
 * Optional capability: modules that can change the control-panel password of
 * an existing remote account.
 *
 * The manager type-checks a module against this interface before offering a
 * remote password change; modules that do not implement it still keep the
 * locally stored password.
 */
interface AccountPasswordChanger
{
    /**
     * @param  array<string, mixed>  $config  already-decrypted module config
     */
    public function changePassword(ServiceInstance $service, string $password, array $config): ProvisioningResult;
}
