<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The supplementary invoice a debit note settles into.
 *
 * Applying an issued debit note raises a linked invoice (an amendment of the
 * original) and stores it here, so the note and the document it produced stay
 * connected. Nullable with nullOnDelete: a note never blocks removing its
 * linked invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_adjustments', function (Blueprint $table) {
            $table->unsignedBigInteger('linked_invoice_id')->nullable()->after('journal_entry_id');
            $table->index('linked_invoice_id');
            $table->foreign('linked_invoice_id')->references('id')->on('invoices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_adjustments', function (Blueprint $table) {
            $table->dropForeign(['linked_invoice_id']);
            $table->dropIndex(['linked_invoice_id']);
            $table->dropColumn('linked_invoice_id');
        });
    }
};
