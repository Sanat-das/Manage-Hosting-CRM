<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Invoice;

/**
 * E-invoice driver: generates or cancels an IRN for an invoice through an
 * IRP. Implementations return normalized data only; persisting it on the
 * invoice is the caller's job.
 */
interface EInvoiceDriver
{
    /** Driver identifier, e.g. 'manual'. */
    public function name(): string;

    /**
     * Generate (or record) the IRN for an invoice.
     *
     * @param  array{irn:string, ack_no?:?string, ack_date?:?string, qr_code?:?string}  $payload
     * @return array{irn:string, ack_no:?string, ack_date:?string, qr_code:?string}
     */
    public function generate(Invoice $invoice, array $payload): array;

    /**
     * Cancel the invoice's IRN.
     *
     * @return array{status:string}
     */
    public function cancel(Invoice $invoice, string $reason): array;
}
