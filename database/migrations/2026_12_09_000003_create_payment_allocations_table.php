<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment-to-invoice allocation ledger.
 *
 * One row per slice of a completed payment applied to an invoice. Rows are
 * append-only: a reversal keeps the row and flips its status, it never
 * deletes it (see PaymentAllocation and PaymentAllocationService).
 *
 * The backfill reconstructs the ledger from the existing data: for every
 * invoice that already carries paid_amount, its completed payments are
 * allocated in id order until paid_amount is covered. The payment engine caps
 * paid_amount at the invoice total, so an excess payment stays unallocated
 * here too — it was already credited to the customer wallet.
 *
 * Drift is tolerated, never repaired: when paid_amount exceeds the completed
 * payments the remainder is left unallocated, and payments beyond paid_amount
 * are left unallocated as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('status', 20)->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index(['payment_id', 'status']);
        });

        $this->backfillExistingAllocations();
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }

    /**
     * Rebuild the ledger for invoices that already recorded money.
     *
     * Driver-portable on purpose: plain query-builder reads and inserts in
     * PHP, chunked by invoice id, with no MySQL-only SQL.
     */
    private function backfillExistingAllocations(): void
    {
        $now = now();

        DB::table('invoices')
            ->where('paid_amount', '>', 0)
            ->chunkById(200, function ($invoices) use ($now): void {
                foreach ($invoices as $invoice) {
                    $remaining = round((float) $invoice->paid_amount, 2);
                    $rows = [];

                    $payments = DB::table('payments')
                        ->where('invoice_id', $invoice->id)
                        ->where('status', 'completed')
                        ->orderBy('id')
                        ->get(['id', 'amount']);

                    foreach ($payments as $payment) {
                        if ($remaining <= 0) {
                            break;
                        }

                        $amount = round(min((float) $payment->amount, $remaining), 2);

                        if ($amount <= 0) {
                            continue;
                        }

                        $rows[] = [
                            'payment_id' => $payment->id,
                            'invoice_id' => $invoice->id,
                            'amount' => $amount,
                            'status' => 'active',
                            'reversed_at' => null,
                            'reversal_reason' => null,
                            'created_by' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        $remaining = round($remaining - $amount, 2);
                    }

                    // A positive $remaining here means paid_amount exceeds the
                    // completed payments (drift); it is left unallocated rather
                    // than invented.
                    if ($rows !== []) {
                        DB::table('payment_allocations')->insert($rows);
                    }
                }
            });
    }
};
