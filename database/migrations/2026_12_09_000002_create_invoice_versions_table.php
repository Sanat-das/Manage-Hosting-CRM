<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable financial version history for invoices.
 *
 * Every money-moving invoice mutation appends one row here with the full
 * before/after snapshot, the changed fields, the actor and the monetary
 * impacts. Rows are never updated or deleted by the application.
 *
 * invoice_id deliberately carries NO foreign key: this is a legal audit
 * record that must survive the invoice row itself, exactly like an audit log.
 * The same applies to restored_from_version_id, which points at an earlier
 * version of the same history.
 *
 * down() drops the table, which is reversible in the migration sense for a
 * freshly created table — but production history must never be dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_versions', function (Blueprint $table) {
            $table->id();

            // No foreign key on purpose: the history outlives the invoice.
            $table->unsignedBigInteger('invoice_id')->index();

            $table->unsignedInteger('version');
            $table->string('change_type', 30);
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable()->index();

            $table->json('snapshot');
            $table->json('changed_fields')->nullable();

            $table->decimal('tax_impact', 14, 2)->default(0);
            $table->decimal('payment_impact', 14, 2)->default(0);
            $table->decimal('accounting_impact', 14, 2)->default(0);

            // No foreign key either: it references invoice_versions.id, an
            // append-only legal record, and must not constrain it.
            $table->unsignedBigInteger('restored_from_version_id')->nullable();

            $table->timestamp('created_at')->nullable()->useCurrent();

            $table->unique(['invoice_id', 'version']);
        });
    }

    public function down(): void
    {
        // Reversible only in the migration sense. Never run this against a
        // database that holds real invoice history.
        Schema::dropIfExists('invoice_versions');
    }
};
