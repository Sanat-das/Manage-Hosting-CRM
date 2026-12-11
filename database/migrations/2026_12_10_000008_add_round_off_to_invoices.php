<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice-level round-off.
 *
 * An invoice total rarely lands on the paisa after GST (₹1,179.999 → 1180.00),
 * and the difference has to be stated on the document rather than hidden in a
 * line. round_off is that stated adjustment: it participates in the total
 * (amount + tax - discount + round_off) and defaults to zero, so every
 * existing invoice keeps its total.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('round_off', 12, 2)->default(0)->after('total');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'round_off')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('round_off');
            });
        }
    }
};
