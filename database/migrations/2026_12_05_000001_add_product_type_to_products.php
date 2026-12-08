<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROVISIONING_MODULES = ['manual', 'cpanel', 'plesk', 'directadmin', 'virtualizor', 'hyperv', 'proxmox', 'custom'];

    private const SHARED_HOSTING_MODULES = ['cpanel', 'plesk', 'directadmin'];

    private const VPS_MODULES = ['virtualizor', 'hyperv', 'proxmox'];

    private const SSL_MODULES = ['ssl'];

    public function up(): void
    {
        if (Schema::hasTable('products')
            && Schema::hasColumn('products', 'provisioning_module')
            && ! Schema::hasColumn('products', 'product_type')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('product_type', 50)->default('other')->after('name');
            });

            DB::table('products')
                ->whereIn('provisioning_module', self::SHARED_HOSTING_MODULES)
                ->update(['product_type' => 'shared_hosting']);

            DB::table('products')
                ->whereIn('provisioning_module', self::VPS_MODULES)
                ->update(['product_type' => 'vps']);

            DB::table('products')
                ->whereIn('provisioning_module', self::SSL_MODULES)
                ->update(['product_type' => 'ssl_certificate']);
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'provisioning_module')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('provisioning_module', 50)->default('manual')->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'product_type')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('product_type');
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'provisioning_module')) {
            DB::table('products')
                ->whereNotIn('provisioning_module', self::PROVISIONING_MODULES)
                ->update(['provisioning_module' => 'manual']);

            Schema::table('products', function (Blueprint $table) {
                $table->enum('provisioning_module', self::PROVISIONING_MODULES)->default('manual')->change();
            });
        }
    }
};
