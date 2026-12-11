<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdminLteRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Per-user allow/deny overrides layered on top of the role RBAC.
 *
 * Tests\TestCase seeds AdminLteRbacSeeder before every test, so the role graph
 * is already present; the one test that re-seeds does so explicitly to prove
 * the compatible billing keys survive a full seeder run.
 */
final class UserPermissionOverrideTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The granular billing catalog this slice adds to the RBAC.
     *
     * @var list<string>
     */
    private const BILLING_CATALOG = [
        'invoice.view',
        'invoice.create',
        'invoice.edit_draft',
        'invoice.edit_issued',
        'invoice.edit_paid',
        'invoice.edit_historical',
        'invoice.change_customer',
        'invoice.change_date',
        'invoice.change_tax',
        'invoice.change_number',
        'invoice.cancel',
        'invoice.amend',
        'invoice.restore',
        'invoice.credit_note',
        'invoice.debit_note',
        'payment.view',
        'payment.create',
        'payment.edit',
        'payment.allocate',
        'payment.reassign',
        'payment.refund',
        'payment.reverse',
        'accounting.adjust',
        'accounting.reverse',
        'accounting.close_period',
        'accounting.reopen_period',
        'audit.view',
        'audit.export',
    ];

    public function test_role_permission_is_inherited(): void
    {
        $user = User::factory()->create();
        $user->assignRole('support');

        $this->assertTrue($user->hasPermission('invoices.view'));
        $this->assertTrue($user->hasPermission('invoice.view'));
    }

    public function test_allow_override_grants_permission_the_role_does_not_have(): void
    {
        $user = User::factory()->create();
        $user->assignRole('support');

        $this->assertFalse($user->hasPermission('invoice.edit_paid'));

        $user->syncPermissionOverrides(['invoice.edit_paid' => 'allow']);

        $this->assertTrue($user->hasPermission('invoice.edit_paid'));
    }

    public function test_deny_override_removes_permission_the_role_grants(): void
    {
        $user = User::factory()->create();
        $user->assignRole('support');

        $this->assertTrue($user->hasPermission('invoices.view'));

        $user->syncPermissionOverrides(['invoices.view' => 'deny']);

        $this->assertFalse($user->hasPermission('invoices.view'));
    }

    public function test_memo_is_invalidated_by_sync_permission_overrides(): void
    {
        $user = User::factory()->create();
        $user->assignRole('support');

        // Prime the memoized resolution first.
        $this->assertFalse($user->hasPermission('invoice.edit_paid'));

        $user->syncPermissionOverrides(['invoice.edit_paid' => 'allow']);

        // Same instance: the memo must have been dropped, not reused.
        $this->assertTrue($user->hasPermission('invoice.edit_paid'));
    }

    public function test_legacy_role_column_still_resolves(): void
    {
        $user = User::factory()->create(['role' => 'support']);

        $this->assertTrue($user->hasPermission('invoices.view'));
    }

    public function test_seeded_roles_receive_the_compatible_billing_permissions(): void
    {
        $this->seed(AdminLteRbacSeeder::class);

        $adminNames = Role::where('name', 'admin')->firstOrFail()->permissions()->pluck('name')->all();
        $missing = array_values(array_diff(self::BILLING_CATALOG, $adminNames));

        $this->assertSame([], $missing, 'admin is missing: '.implode(', ', $missing));

        $support = Role::where('name', 'support')->firstOrFail();
        $this->assertTrue($support->permissions()->where('name', 'invoice.view')->exists());
        $this->assertFalse($support->permissions()->where('name', 'invoice.edit_paid')->exists());

        $sales = Role::where('name', 'sales')->firstOrFail();
        $this->assertTrue($sales->permissions()->where('name', 'invoice.edit_draft')->exists());
    }

    public function test_sync_permission_overrides_replaces_previous_overrides_and_stores_effect(): void
    {
        $user = User::factory()->create();

        $invoiceView = Permission::where('name', 'invoice.view')->firstOrFail();
        $paymentView = Permission::where('name', 'payment.view')->firstOrFail();

        $user->syncPermissionOverrides([
            'invoice.view' => 'allow',
            'payment.view' => 'deny',
        ]);

        $this->assertDatabaseHas('adminlte_permission_user', [
            'user_id' => $user->id,
            'permission_id' => $invoiceView->id,
            'effect' => 'allow',
        ]);
        $this->assertDatabaseHas('adminlte_permission_user', [
            'user_id' => $user->id,
            'permission_id' => $paymentView->id,
            'effect' => 'deny',
        ]);

        $user->syncPermissionOverrides(['payment.view' => 'allow']);

        $this->assertDatabaseMissing('adminlte_permission_user', [
            'user_id' => $user->id,
            'permission_id' => $invoiceView->id,
        ]);
        $this->assertDatabaseHas('adminlte_permission_user', [
            'user_id' => $user->id,
            'permission_id' => $paymentView->id,
            'effect' => 'allow',
        ]);
        $this->assertSame(1, $user->permissionOverrides()->count());
    }
}
