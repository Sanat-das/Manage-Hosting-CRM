<?php

declare(strict_types=1);

namespace App\Modules\Ssl\Data;

/**
 * Provider-agnostic certificate request built from a service instance.
 */
final class SslIssueRequest
{
    public function __construct(
        public readonly string $domain,
        public readonly string $certificateType = 'single',
        public readonly ?string $contactEmail = null,
        public readonly ?int $orderId = null,
        public readonly ?int $customerId = null,
        public readonly ?string $csr = null,
        public readonly ?string $san = null,
        public readonly ?string $approverEmail = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'domain' => $this->domain,
            'certificate_type' => $this->certificateType,
            'contact_email' => $this->contactEmail,
            'order_id' => $this->orderId,
            'customer_id' => $this->customerId,
            'csr' => $this->csr,
            'san' => $this->san,
            'approver_email' => $this->approverEmail,
        ], static fn ($value): bool => $value !== null && $value !== '');
    }
}
