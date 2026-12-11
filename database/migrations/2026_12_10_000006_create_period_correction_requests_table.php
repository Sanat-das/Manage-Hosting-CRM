<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correction requests for invoices frozen by a locked or closed period.
 *
 * A request names the invoice, the period it was frozen in and who asked for
 * the correction. An authorized decision (approve/reject) or the requester's
 * cancellation closes it; approval re-opens the period through the audited
 * transitions so the actual edit can go through the normal guarded path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('period_correction_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('financial_period_id')->constrained('financial_periods')->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->unsignedBigInteger('invoice_version_id')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index(['financial_period_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('period_correction_requests');
    }
};
