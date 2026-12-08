<?php

declare(strict_types=1);

namespace App\Modules\Ssl\Data;

/**
 * Outcome of a provider issue call: the remote certificate id plus the dates
 * and status the local registry mirrors.
 */
final class SslIssueResult
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(
        public readonly bool $success,
        public readonly ?string $externalId = null,
        public readonly string $status = 'pending',
        public readonly ?string $issueDate = null,
        public readonly ?string $expiryDate = null,
        public readonly ?string $message = null,
        public readonly array $data = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function ok(
        ?string $externalId,
        string $status = 'pending',
        ?string $issueDate = null,
        ?string $expiryDate = null,
        ?string $message = null,
        array $data = [],
    ): self {
        return new self(true, $externalId, $status, $issueDate, $expiryDate, $message, $data);
    }

    public static function fail(string $message): self
    {
        return new self(false, message: $message);
    }
}
