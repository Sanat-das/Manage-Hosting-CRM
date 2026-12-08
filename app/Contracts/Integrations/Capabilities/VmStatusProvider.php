<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

use App\Models\PanelAccount;

/**
 * Optional capability: modules that can probe the live state of the VM or VPS
 * recorded for a panel account.
 *
 * The manager type-checks a module against this interface before routing a
 * status call to it; modules that do not implement it are treated as unable
 * to report recorded VM state.
 */
interface VmStatusProvider
{
    /** Live probe payload for the recorded VM; 'exists' may be null when unreachable. */
    public function recordedVmState(PanelAccount $account): array;
}
