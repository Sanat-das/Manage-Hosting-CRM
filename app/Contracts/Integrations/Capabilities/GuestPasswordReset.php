<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

use App\Contracts\Integrations\ProvisioningResult;
use App\Models\ServiceInstance;

/**
 * Optional capability: modules that can reset the guest OS administrator
 * password of the VM behind a service instance.
 *
 * The manager type-checks a module against this interface before routing a
 * password-reset call to it; modules that do not implement it are treated as
 * unable to reset guest credentials.
 */
interface GuestPasswordReset
{
    /** Reset the guest administrator password to $newPassword. */
    public function resetGuestAdminPassword(ServiceInstance $service, string $newPassword, ?string $username = null, ?string $currentPassword = null): ProvisioningResult;
}
