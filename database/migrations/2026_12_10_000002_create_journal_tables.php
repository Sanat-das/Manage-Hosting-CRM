<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal double-entry billing journal: chart of accounts, journal entries
 * and their lines.
 *
 * An entry is one economic event (an invoice raised, a payment received) and
 * each line debits or credits one ledger account; the debits and credits of an
 * entry must balance. Entries are posted idempotently per source and event by
 * JournalPostingService, and are never deleted or edited: a correction is a
 * reversal entry.
 *
 * source_type/source_id are a morph to whatever business document caused the
 * event. The unique index on (source_type, source_id, event) is the database's
 * half of the idempotency guarantee (NULL sources are distinct in SQL, so the
 * service's own lookup covers sourceless entries).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->enum('type', ['asset', 'liability', 'equity', 'revenue', 'expense']);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('entry_no')->unique();
            $table->date('entry_date');
            $table->string('event', 50);
            $table->string('source_type', 100)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('memo')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['source_type', 'source_id', 'event']);
            $table->index('entry_date');
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $table->foreignId('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->string('description', 255)->nullable();
            $table->timestamps();
            $table->index('journal_entry_id');
            $table->index('ledger_account_id');
        });

        $now = now();

        DB::table('ledger_accounts')->insertOrIgnore([
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1200', 'name' => 'Cash and Bank', 'type' => 'asset', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1300', 'name' => 'Customer Credits', 'type' => 'liability', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '2100', 'name' => 'GST Output - CGST', 'type' => 'liability', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '2110', 'name' => 'GST Output - SGST', 'type' => 'liability', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '2120', 'name' => 'GST Output - IGST', 'type' => 'liability', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '4000', 'name' => 'Sales Revenue', 'type' => 'revenue', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '4100', 'name' => 'Sales Discount', 'type' => 'revenue', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '4200', 'name' => 'Sales Returns', 'type' => 'revenue', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '4900', 'name' => 'Round-off', 'type' => 'revenue', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('ledger_accounts');
    }
};
