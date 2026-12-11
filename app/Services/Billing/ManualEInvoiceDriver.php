<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\EInvoiceDriver;
use App\Models\Invoice;
use InvalidArgumentException;

/**
 * Manual e-invoice driver: the admin obtained the IRN from the IRP web portal
 * and records it here. No external API is called and nothing is filed.
 *
 * Like every EInvoiceDriver it returns normalized data only and persists
 * nothing; the caller owns writing the values onto the invoice.
 */
class ManualEInvoiceDriver implements EInvoiceDriver
{
    public function name(): string
    {
        return 'manual';
    }

    /**
     * {@inheritDoc}
     *
     * The IRN is required; the optional acknowledgement fields are trimmed,
     * and empty strings come back as null.
     */
    public function generate(Invoice $invoice, array $payload): array
    {
        $irn = trim((string) ($payload['irn'] ?? ''));

        if ($irn === '') {
            throw new InvalidArgumentException('An IRN is required to record an e-invoice.');
        }

        return [
            'irn' => $irn,
            'ack_no' => $this->normalizeOptional($payload['ack_no'] ?? null),
            'ack_date' => $this->normalizeOptional($payload['ack_date'] ?? null),
            'qr_code' => $this->normalizeOptional($payload['qr_code'] ?? null),
        ];
    }

    /**
     * {@inheritDoc}
     *
     * Reports the cancellation but persists nothing: the caller writes the
     * status, timestamp and reason onto the invoice.
     */
    public function cancel(Invoice $invoice, string $reason): array
    {
        return ['status' => 'cancelled'];
    }

    private function normalizeOptional(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
