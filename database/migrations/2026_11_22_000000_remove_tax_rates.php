<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire the `tax_rates` reference table.
 *
 * The table held only demo/reference rate rows and is no longer part of the
 * application: its routes, controller and model are removed alongside it.
 * The `tax-rates.view` / `tax-rates.manage` permissions are retired too.
 */
return new class extends Migration
{
    /** @var array<string, string> permission name => label */
    private const PERMISSIONS = [
        'tax-rates.view' => 'View Tax Rates',
        'tax-rates.manage' => 'Manage Tax Rates',
    ];

    public function up(): void
    {
        if (Schema::hasTable('adminlte_permissions')) {
            $permissionIds = DB::table('adminlte_permissions')
                ->whereIn('name', array_keys(self::PERMISSIONS))
                ->pluck('id');

            if ($permissionIds->isNotEmpty()) {
                $roleIds = collect();

                if (Schema::hasTable('adminlte_permission_role')) {
                    $roleIds = DB::table('adminlte_permission_role')
                        ->whereIn('permission_id', $permissionIds)
                        ->pluck('role_id')
                        ->unique();

                    DB::table('adminlte_permission_role')
                        ->whereIn('permission_id', $permissionIds)
                        ->delete();
                }

                DB::table('adminlte_permissions')
                    ->whereIn('id', $permissionIds)
                    ->delete();

                // A role whose only grants were the retired permissions is itself
                // retired: drop its user links too. Roles that still hold other
                // permissions (admin holds the whole inventory) are untouched.
                if ($roleIds->isNotEmpty() && Schema::hasTable('adminlte_role_user')) {
                    $orphanedRoleIds = $roleIds->reject(
                        fn (int $roleId): bool => DB::table('adminlte_permission_role')
                            ->where('role_id', $roleId)
                            ->exists()
                    );

                    if ($orphanedRoleIds->isNotEmpty()) {
                        DB::table('adminlte_role_user')
                            ->whereIn('role_id', $orphanedRoleIds)
                            ->delete();
                    }
                }
            }
        }

        Schema::dropIfExists('tax_rates');
    }

    public function down(): void
    {
        if (! Schema::hasTable('tax_rates')) {
            Schema::create('tax_rates', function (Blueprint $table): void {
                $table->id();
                $table->string('name')->nullable();
                $table->decimal('rate', 10, 2);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('adminlte_permissions') && Schema::hasTable('adminlte_roles')) {
            $now = now();
            $adminRoleId = DB::table('adminlte_roles')->where('name', 'admin')->value('id');

            foreach (self::PERMISSIONS as $name => $label) {
                $id = DB::table('adminlte_permissions')->where('name', $name)->value('id');

                if ($id === null) {
                    $id = DB::table('adminlte_permissions')->insertGetId([
                        'name' => $name,
                        'label' => $label,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                if ($adminRoleId !== null && Schema::hasTable('adminlte_permission_role')) {
                    DB::table('adminlte_permission_role')->firstOrCreate([
                        'permission_id' => $id,
                        'role_id' => $adminRoleId,
                    ]);
                }
            }
        }
    }
};
