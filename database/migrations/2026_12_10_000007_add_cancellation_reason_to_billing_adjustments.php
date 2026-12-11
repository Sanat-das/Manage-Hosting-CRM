<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a credit or debit note was cancelled.
 *
 * A draft or issued note that has not moved money can be cancelled; the
 * reason is kept beside cancelled_at so the lifecycle stays auditable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_adjustments', function (Blueprint $table) {
            $table->text('cancellation_reason')->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('billing_adjustments', function (Blueprint $table) {
            $table->dropColumn('cancellation_reason');
        });
    }
};
