<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\InvoicePaid;
use App\Models\HostingAccount;
use App\Models\Invoice;
use App\Services\HostingService;
use App\Support\Logging\AppLog;
use Throwable;

/**
 * Lift a non-payment suspension once the customer has settled everything.
 *
 * The overdue command suspends the hosting row with a reason starting
 * "Unpaid invoice" or "Renewal due". Paying that invoice used to leave the
 * service down until an admin clicked reactivate. Only those suspension
 * reasons are touched, so an admin's own suspension is never lifted.
 */
final class UnsuspendOnPayment
{
    public function __construct(private readonly HostingService $hosting) {}

    public function handle(InvoicePaid $event): void
    {
        $invoice = $event->invoice->fresh();

        if (! $invoice->isFullyPaid() || $invoice->customer_id === null) {
            return;
        }

        // Still owes on another invoice: keep the service suspended.
        $stillOwed = Invoice::query()
            ->where('customer_id', $invoice->customer_id)
            ->where('id', '!=', $invoice->id)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_OVERDUE, Invoice::STATUS_PARTIAL])
            ->exists();

        if ($stillOwed) {
            return;
        }

        HostingAccount::query()
            ->where('customer_id', $invoice->customer_id)
            ->where('status', HostingService::STATUS_SUSPENDED)
            ->where(function ($query): void {
                $query->where('suspended_reason', 'like', 'Unpaid invoice%')
                    ->orWhere('suspended_reason', 'like', 'Renewal due%');
            })
            ->get()
            ->each(function (HostingAccount $account): void {
                try {
                    $this->hosting->unsuspend($account);
                } catch (Throwable $e) {
                    AppLog::billing()->warning('Could not lift the non-payment suspension after payment', [
                        'hosting_account_id' => $account->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }
}
