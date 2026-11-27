<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Normalize the polymorphic IP-owner type to canonical morph classes so a
 * single owner field can represent HostingAccount, Server, Device and
 * InventoryItem leases. MySQL/MariaDB + SQLite compatible.
 *
 * The ENUM is WIDENED, never narrowed: the legacy short strings are kept so a
 * writer that still emits 'device'/'server'/'customer'/'service' keeps working
 * after deployment; the four FQCNs added here are what normalization writes.
 *
 * Data rewrite (idempotent, transaction-wrapped, repeated on both history
 * columns and the live table):
 *   device   -> App\Models\Device
 *   server   -> App\Models\Server
 *   customer -> App\Models\Customer
 *   service  -> App\Models\ServiceInstance
 *
 * ENUM cutover mirrors 2026_11_19_000002: widen to the union, swap the data,
 * then re-apply the final widened definition. The final re-apply also restores
 * the CHECK constraint SQLite silently drops during its table rebuild.
 *
 * down() reverses the rewrite and restores the legacy ENUM. Never run down()
 * on prod after new-code traffic has written FQCN values — rows typed as
 * App\Models\InventoryItem have no legacy equivalent.
 */
return new class extends Migration
{
    /**
     * Pre-migration ENUM, verbatim from 2026_11_19_000002:42.
     *
     * @var array<int, string>
     */
    private const ASSIGNED_TO_TYPES_LEGACY = ['service', 'server', 'customer', 'device', 'App\Models\HostingAccount'];

    /**
     * Final ENUM: legacy values plus the canonical morph classes. Kept wide
     * on purpose — removing the legacy strings would break lagging writers.
     *
     * @var array<int, string>
     */
    private const ASSIGNED_TO_TYPES_WIDENED = [
        'service',
        'server',
        'customer',
        'device',
        'App\Models\HostingAccount',
        'App\Models\Device',
        'App\Models\Customer',
        'App\Models\ServiceInstance',
        'App\Models\Server',
        'App\Models\InventoryItem',
    ];

    /**
     * Legacy short morph string => canonical morph class.
     *
     * @var array<string, string>
     */
    private const TYPE_REWRITE = [
        'device' => 'App\Models\Device',
        'server' => 'App\Models\Server',
        'customer' => 'App\Models\Customer',
        'service' => 'App\Models\ServiceInstance',
    ];

    public function up(): void
    {
        // 1. Widen: the FQCN values must exist in the ENUM before any UPDATE.
        $this->alterAssignedToTypeEnum(self::ASSIGNED_TO_TYPES_WIDENED);

        // 2. Swap: legacy short strings -> FQCNs, in every assigned_to_type column.
        $this->rewriteAssignedToTypes(self::TYPE_REWRITE);

        // 3. Re-apply the final (widened) ENUM. SQLite's `->change()` rebuild
        //    drops the enum CHECK constraint; re-apply it after the rebuild.
        $this->alterAssignedToTypeEnum(self::ASSIGNED_TO_TYPES_WIDENED);
    }

    public function down(): void
    {
        // Re-apply the union ENUM first: it accepts both FQCNs and legacy
        // strings, so the reverse data UPDATE is safe on MySQL/MariaDB.
        $this->alterAssignedToTypeEnum(self::ASSIGNED_TO_TYPES_WIDENED);

        $this->rewriteAssignedToTypes(array_flip(self::TYPE_REWRITE));

        // Restore the legacy definition (mirrors 2026_11_19_000002:148-150).
        $this->alterAssignedToTypeEnum(self::ASSIGNED_TO_TYPES_LEGACY);
    }

    /**
     * Rewrite the three owner-type columns in one transaction. WHERE clauses
     * match only the source values, so a re-run is a no-op.
     *
     * @param  array<string, string>  $mapping  source value => target value
     */
    private function rewriteAssignedToTypes(array $mapping): void
    {
        DB::transaction(function () use ($mapping): void {
            foreach ($mapping as $from => $to) {
                DB::table('ip_addresses')->where('assigned_to_type', $from)->update(['assigned_to_type' => $to]);
                DB::table('ip_allocation_history')->where('previous_assigned_to_type', $from)->update(['previous_assigned_to_type' => $to]);
                DB::table('ip_allocation_history')->where('new_assigned_to_type', $from)->update(['new_assigned_to_type' => $to]);
            }
        });
    }

    /**
     * ALTER the ip_addresses.assigned_to_type ENUM. MySQL/MariaDB gets DDL
     * with doubled backslashes (MySQL parses backslash escapes inside ENUM
     * literals). SQLite rebuilds the table via `->change()`.
     *
     * @param  array<int, string>  $types
     */
    private function alterAssignedToTypeEnum(array $types): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $literals = implode(',', array_map(fn (string $type) => "'".str_replace('\\', '\\\\', $type)."'", $types));
            DB::statement("ALTER TABLE ip_addresses MODIFY assigned_to_type ENUM({$literals}) NULL");

            return;
        }

        Schema::table('ip_addresses', function (Blueprint $table) use ($types) {
            $table->enum('assigned_to_type', $types)->nullable()->change();
        });
    }
};
