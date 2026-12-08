<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Capabilities;

use App\Models\Server;

/**
 * Optional capability: modules whose control panel has a browser UI the
 * operator can open for an account (WHM, Plesk, DirectAdmin).
 *
 * The manager type-checks a module against this interface before offering a
 * panel link; compute-only modules do not implement it.
 */
interface PanelAccessProvider
{
    /** Human name of the panel, e.g. "WHM". */
    public function panelLabel(): string;

    /** Browser URL for the panel on this server, or null when it cannot be built. */
    public function panelUrl(Server $server): ?string;
}
