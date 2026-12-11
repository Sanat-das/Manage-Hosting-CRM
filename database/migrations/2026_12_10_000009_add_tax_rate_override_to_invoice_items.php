<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-line GST rate override.
 *
 * A line normally takes its GST rate from the global settings or the product.
 * Some lines need an explicit rate instead (a concession rate, a fully exempt
 * line at 0), and the rate must survive edits and appear in the version
 * history. Nullable: every existing line keeps its automatic treatment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->decimal('tax_rate_override', 5, 2)->nullable()->after('gst_rate');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice_items', 'tax_rate_override')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                $table->dropColumn('tax_rate_override');
            });
        }
    }
};
