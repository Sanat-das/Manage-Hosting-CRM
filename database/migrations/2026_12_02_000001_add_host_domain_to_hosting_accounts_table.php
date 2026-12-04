<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->string('host_domain')->nullable()->after('domain');
        });

        DB::statement("UPDATE hosting_accounts SET host_domain = COALESCE(NULLIF(TRIM(host_name), ''), NULLIF(TRIM(domain), ''))");
    }

    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->dropColumn('host_domain');
        });
    }
};
