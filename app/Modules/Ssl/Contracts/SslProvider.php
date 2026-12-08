<?php

declare(strict_types=1);

namespace App\Modules\Ssl\Contracts;

use App\Modules\Ssl\Data\SslIssueRequest;
use App\Modules\Ssl\Data\SslIssueResult;

/**
 * Driver contract for one SSL certificate authority or reseller API.
 *
 * A provider receives the already-decrypted product config (API URL, key,
 * account id, TLS preference) and translates the module's generic issue and
 * revoke calls into that authority's API. Providers are registered in
 * SslProviderRegistry, so adding an authority never touches the Ssl module.
 */
interface SslProvider
{
    /** Whether the config carries everything this provider needs to call its API. */
    public function isConfigured(array $config): bool;

    public function issue(SslIssueRequest $request, array $config): SslIssueResult;

    public function revoke(string $externalId, array $config): bool;
}
