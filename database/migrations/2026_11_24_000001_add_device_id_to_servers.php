<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add the forward `servers.device_id` link of the
 * `HostingAccount -> Server -> Device -> InventoryItem` chain.
 * The inverse is `Device::servers()`. Nullable FK, `nullOnDelete`: deleting a
 * Device detaches its Servers instead of blocking the delete. Existing rows
 * are untouched (null) — linking is an admin action, no backfill is performed.
 *
 * `servers.ip_address` (the plain-string panel/SSH host used by the Proxmox,
 * Virtualizor, Plesk, HyperV, cPanel and DirectAdmin clients) is deliberately
 * NOT touched — it is not an IPAM lease.
 *
 * down() drops the FK, index and column. Never run down() on prod after
 * new-code traffic has written device_id values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedBigInteger('device_id')->nullable()->after('id');
            $table->index('device_id');
            $table->foreign('device_id', 'servers_device_id_foreign')->references('id')->on('devices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropForeign(['device_id']);
            $table->dropIndex(['device_id']);
            $table->dropColumn('device_id');
        });
    }
};
