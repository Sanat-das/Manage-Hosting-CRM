<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting periods (financial periods).
 *
 * An invoice's document date decides which period it belongs to. A period
 * that is locked or closed freezes the financial edits of every invoice
 * inside it; only an authorized adjustment (accounting.reopen_period) may
 * pass. Status moves open -> locked -> closed, with reopen as the controlled
 * correction step from closed back to locked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_periods', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->date('start_date');
            $table->date('end_date');
            $table->enum('status', ['open', 'locked', 'closed'])->default('open');
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['start_date', 'end_date']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_periods');
    }
};
