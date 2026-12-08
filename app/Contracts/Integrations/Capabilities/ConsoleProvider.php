<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

/**
 * Optional capability: modules that expose a browser console (RDP/VNC) for
 * their VMs.
 *
 * The manager type-checks a module against this interface before offering a
 * console link; modules that do not implement it get no console action.
 */
interface ConsoleProvider
{
    /** Named route that renders this module's console, or null when unavailable. */
    public function consoleRoute(): ?string;
}
