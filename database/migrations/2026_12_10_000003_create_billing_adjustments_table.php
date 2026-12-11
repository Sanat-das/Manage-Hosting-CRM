<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit and debit note documents (billing adjustments).
 *
 * A note is raised against an invoice, snapshots the buyer details and the
 * GST breakdown when it is created, and is numbered per financial year when
 * it is issued (CN-2627-00001 / DN-2627-00001). The receivable reduction and
 * wallet credit columns are written when the note is applied in a later step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_no', 30)->nullable()->unique();
            $table->enum('type', ['credit', 'debit']);
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->date('adjustment_date');
            $table->text('reason')->nullable();
            $table->enum('status', ['draft', 'issued', 'applied', 'cancelled'])->default('draft');
            $table->string('place_of_supply_code', 2)->nullable();
            $table->string('billing_name', 255)->nullable();
            $table->text('billing_address')->nullable();
            $table->string('customer_gstin', 20)->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('cgst_rate', 5, 2)->nullable();
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_rate', 5, 2)->nullable();
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_rate', 5, 2)->nullable();
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('tax', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('receivable_reduction', 14, 2)->default(0);
            $table->decimal('wallet_credit', 14, 2)->default(0);
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamps();

            $table->index('invoice_id');
            $table->index('customer_id');
            $table->index('journal_entry_id');

            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
            $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
        });

        Schema::create('billing_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('adjustment_id')->constrained('billing_adjustments')->cascadeOnDelete();
            $table->unsignedBigInteger('invoice_item_id')->nullable();
            $table->string('description', 255);
            $table->string('hsn_sac_code', 20)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->boolean('gst_enabled')->default(false);
            $table->decimal('gst_rate', 5, 2)->nullable();
            $table->enum('gst_type', ['standard', 'exempt', 'reverse_charge'])->nullable();
            $table->decimal('cgst_rate', 5, 2)->nullable();
            $table->decimal('cgst_amount', 12, 2)->nullable();
            $table->decimal('sgst_rate', 5, 2)->nullable();
            $table->decimal('sgst_amount', 12, 2)->nullable();
            $table->decimal('igst_rate', 5, 2)->nullable();
            $table->decimal('igst_amount', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_adjustment_items');
        Schema::dropIfExists('billing_adjustments');
    }
};
