<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the granular billing permission catalog and per-user allow/deny
 * overrides on top of the role RBAC.
 *
 * Role links are backfilled from the coarse permissions they already hold, so
 * every existing role keeps exactly the access it had before this migration.
 * The per-user pivot starts empty; overrides are opt-in.
 *
 * Idempotent: permission rows and pivot links are inserted with
 * insertOrIgnore, so a re-run (or a seeder that got there first) is a no-op.
 */
return new class extends Migration
{
    /**
     * The granular billing permission catalog, name => label.
     *
     * @return array<string, string>
     */
    private function catalog(): array
    {
        return [
            'invoice.view' => 'View Invoice',
            'invoice.create' => 'Create Invoice',
            'invoice.edit_draft' => 'Edit Draft Invoice',
            'invoice.edit_issued' => 'Edit Issued Invoice',
            'invoice.edit_paid' => 'Edit Paid Invoice',
            'invoice.edit_historical' => 'Edit Historical Invoice',
            'invoice.change_customer' => 'Change Customer Invoice',
            'invoice.change_date' => 'Change Date Invoice',
            'invoice.change_tax' => 'Change Tax Invoice',
            'invoice.change_number' => 'Change Number Invoice',
            'invoice.cancel' => 'Cancel Invoice',
            'invoice.amend' => 'Amend Invoice',
            'invoice.restore' => 'Restore Invoice',
            'invoice.credit_note' => 'Credit Note Invoice',
            'invoice.debit_note' => 'Debit Note Invoice',
            'payment.view' => 'View Payments',
            'payment.create' => 'Record Payments',
            'payment.edit' => 'Edit Payment',
            'payment.allocate' => 'Allocate Payment',
            'payment.reassign' => 'Reassign Payment',
            'payment.refund' => 'Refund Payment',
            'payment.reverse' => 'Reverse Payment',
            'accounting.adjust' => 'Adjust Accounting',
            'accounting.reverse' => 'Reverse Accounting',
            'accounting.close_period' => 'Close Period',
            'accounting.reopen_period' => 'Reopen Period',
            'audit.view' => 'View Audit Trail',
            'audit.export' => 'Export Audit Trail',
        ];
    }

    public function up(): void
    {
        Schema::create('adminlte_permission_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permission_id')->constrained('adminlte_permissions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('effect', 10)->default('allow');
            $table->timestamps();
            $table->unique(['permission_id', 'user_id']);
        });

        if (! Schema::hasTable('adminlte_permissions')) {
            return;
        }

        $catalog = $this->catalog();
        $now = now();

        DB::table('adminlte_permissions')->insertOrIgnore(
            array_map(
                static fn (string $name, string $label): array => [
                    'name' => $name,
                    'label' => $label,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                array_keys($catalog),
                array_values($catalog),
            ),
        );

        $this->backfillRoleGrants($catalog);
    }

    /**
     * Preserve existing behaviour: each coarse permission a role already holds
     * implies its granular counterparts, and admin gets the whole catalog.
     *
     * @param  array<string, string>  $catalog
     */
    private function backfillRoleGrants(array $catalog): void
    {
        if (! Schema::hasTable('adminlte_roles') || ! Schema::hasTable('adminlte_permission_role')) {
            return;
        }

        $permissionIds = DB::table('adminlte_permissions')
            ->whereIn('name', array_keys($catalog))
            ->pluck('id', 'name');

        $roleIds = DB::table('adminlte_roles')->pluck('id', 'name');

        /** @var array<string, array{role_id: int|string, permission_id: int|string}> $grants */
        $grants = [];

        $grant = static function (int|string|null $roleId, int|string|null $permissionId) use (&$grants): void {
            if ($roleId === null || $permissionId === null) {
                return;
            }

            $grants[$roleId.':'.$permissionId] = [
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ];
        };

        $adminRoleId = $roleIds['admin'] ?? null;

        if ($adminRoleId !== null) {
            foreach ($permissionIds as $permissionId) {
                $grant($adminRoleId, $permissionId);
            }
        }

        /** @var array<int|string, array<string, true>> $held */
        $held = [];

        $links = DB::table('adminlte_permission_role')
            ->join('adminlte_permissions', 'adminlte_permissions.id', '=', 'adminlte_permission_role.permission_id')
            ->get(['adminlte_permission_role.role_id', 'adminlte_permissions.name']);

        foreach ($links as $link) {
            $held[$link->role_id][(string) $link->name] = true;
        }

        $invoicePermissions = array_keys(array_filter(
            $catalog,
            static fn (string $name): bool => str_starts_with($name, 'invoice.'),
            ARRAY_FILTER_USE_KEY,
        ));

        foreach ($held as $roleId => $names) {
            if (isset($names['invoices.view'])) {
                $grant($roleId, $permissionIds['invoice.view'] ?? null);
            }

            if (isset($names['invoices.edit'])) {
                foreach ($invoicePermissions as $name) {
                    $grant($roleId, $permissionIds[$name] ?? null);
                }
            }

            if (isset($names['payments.view'])) {
                $grant($roleId, $permissionIds['payment.view'] ?? null);
            }

            if (isset($names['payments.create'])) {
                foreach (['payment.create', 'payment.allocate', 'payment.refund'] as $name) {
                    $grant($roleId, $permissionIds[$name] ?? null);
                }
            }
        }

        if ($grants !== []) {
            DB::table('adminlte_permission_role')->insertOrIgnore(array_values($grants));
        }
    }

    public function down(): void
    {
        $names = array_keys($this->catalog());

        if (Schema::hasTable('adminlte_permissions')) {
            $permissionIds = DB::table('adminlte_permissions')->whereIn('name', $names)->pluck('id');

            if ($permissionIds->isNotEmpty()) {
                if (Schema::hasTable('adminlte_permission_role')) {
                    DB::table('adminlte_permission_role')->whereIn('permission_id', $permissionIds)->delete();
                }

                if (Schema::hasTable('adminlte_permission_user')) {
                    DB::table('adminlte_permission_user')->whereIn('permission_id', $permissionIds)->delete();
                }

                DB::table('adminlte_permissions')->whereIn('id', $permissionIds)->delete();
            }
        }

        Schema::dropIfExists('adminlte_permission_user');
    }
};
