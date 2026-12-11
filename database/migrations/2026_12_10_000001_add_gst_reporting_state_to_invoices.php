<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GST reporting state on sales invoices: the e-invoice (IRN) data returned
 * by the IRP and the invoice's place in the GSTR-1 return.
 *
 * These columns are a record of what was reported, not a source of tax
 * truth: the invoice's own GST breakdown stays where it is. Once an IRN is
 * generated or the invoice is carried in GSTR-1, the document fields feeding
 * that record are frozen (see Invoice::gstLockedFields) and corrections go
 * through a credit/debit note, an IRN cancellation or a reissue.
 *
 * amendment_of_invoice_id deliberately has no foreign key: an amendment
 * pointer must never block retaining (or pruning) the original invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('irn', 64)->nullable()->after('remarks')->index();
            $table->string('irn_status', 20)->default('not_applicable')->after('irn');
            $table->string('ack_no', 20)->nullable()->after('irn_status');
            $table->dateTime('ack_date')->nullable()->after('ack_no');
            $table->text('qr_code')->nullable()->after('ack_date');
            $table->dateTime('irn_generated_at')->nullable()->after('qr_code');
            $table->dateTime('irn_cancelled_at')->nullable()->after('irn_generated_at');
            $table->string('irn_cancel_reason', 255)->nullable()->after('irn_cancelled_at');
            $table->string('gstr1_period', 7)->nullable()->after('irn_cancel_reason');
            $table->string('gstr1_status', 20)->default('not_reported')->after('gstr1_period');
            $table->dateTime('gstr1_reported_at')->nullable()->after('gstr1_status');
            $table->unsignedBigInteger('amendment_of_invoice_id')->nullable()->after('gstr1_reported_at')->index();

            $table->index(['gstr1_status', 'gstr1_period']);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'irn')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex(['irn']);
            });
        }

        if (Schema::hasColumn('invoices', 'amendment_of_invoice_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex(['amendment_of_invoice_id']);
            });
        }

        if (Schema::hasColumn('invoices', 'gstr1_status') && Schema::hasColumn('invoices', 'gstr1_period')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropIndex(['gstr1_status', 'gstr1_period']);
            });
        }

        $columns = array_values(array_filter(
            [
                'irn',
                'irn_status',
                'ack_no',
                'ack_date',
                'qr_code',
                'irn_generated_at',
                'irn_cancelled_at',
                'irn_cancel_reason',
                'gstr1_period',
                'gstr1_status',
                'gstr1_reported_at',
                'amendment_of_invoice_id',
            ],
            fn (string $column): bool => Schema::hasColumn('invoices', $column)
        ));

        if ($columns !== []) {
            Schema::table('invoices', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
