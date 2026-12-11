<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPanelUsers;
use Tests\TestCase;

/**
 * The per-user permission override editor on the staff user detail page.
 *
 * Overrides layer on top of the role RBAC: allow grants a name no role did,
 * deny removes a role-granted one, inherit drops the override and falls back
 * to the role.
 */
final class PermissionOverrideUiTest extends TestCase
{
    use CreatesPanelUsers;
    use RefreshDatabase;

    private function authorizedAdmin(): User
    {
        return $this->panelUserWithPermissions('users.view', 'users.edit');
    }

    private function targetUser(string $role = 'support'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function syncUrl(User $target): string
    {
        return route('admin.users.permissions.sync', $target);
    }

    public function test_authorized_admin_sees_the_override_form_with_the_granular_catalog(): void
    {
        $actor = $this->authorizedAdmin();
        $target = $this->targetUser();
        $target->syncPermissionOverrides(['invoice.view' => 'deny']);

        $response = $this->actingAs($actor)->get(route('admin.users.show', $target));

        $response->assertOk()
            ->assertSee('Permission overrides')
            ->assertSee('Inherit')
            ->assertSee('Allow')
            ->assertSee('Deny')
            ->assertSee('invoice.view')
            ->assertSee('payment.view')
            ->assertSee('accounting.adjust')
            ->assertSee('audit.view');

        $response->assertSee('name="overrides[invoice.view]"', false);
        $response->assertSee('value="deny" selected', false);

        // The catalog is the granular billing set, not the legacy plural names.
        $response->assertDontSee('invoices.view');
    }

    public function test_allow_override_grants_a_permission_the_role_lacks(): void
    {
        $actor = $this->authorizedAdmin();
        $target = $this->targetUser();

        $this->assertFalse($target->hasPermission('invoice.edit_paid'));

        $this->actingAs($actor)
            ->post($this->syncUrl($target), ['overrides' => ['invoice.edit_paid' => 'allow']])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($target->fresh()->hasPermission('invoice.edit_paid'));
    }

    public function test_deny_override_revokes_a_role_granted_permission(): void
    {
        $actor = $this->authorizedAdmin();
        $target = $this->targetUser();

        $this->assertTrue($target->hasPermission('invoice.view'));

        $this->actingAs($actor)
            ->post($this->syncUrl($target), ['overrides' => ['invoice.view' => 'deny']])
            ->assertRedirect();

        $this->assertFalse($target->fresh()->hasPermission('invoice.view'));
    }

    public function test_inherit_removes_an_existing_override_and_falls_back_to_the_role(): void
    {
        $target = $this->targetUser();
        $permissionId = Permission::where('name', 'invoice.view')->value('id');

        $target->syncPermissionOverrides(['invoice.view' => 'deny']);
        $this->assertFalse($target->fresh()->hasPermission('invoice.view'));

        $this->actingAs($this->authorizedAdmin())
            ->post($this->syncUrl($target), ['overrides' => ['invoice.view' => 'inherit']])
            ->assertRedirect();

        $this->assertTrue($target->fresh()->hasPermission('invoice.view'));
        $this->assertDatabaseMissing('adminlte_permission_user', [
            'user_id' => $target->id,
            'permission_id' => $permissionId,
        ]);
    }

    public function test_an_invalid_effect_is_rejected(): void
    {
        $target = $this->targetUser();

        $this->actingAs($this->authorizedAdmin())
            ->from(route('admin.users.show', $target))
            ->post($this->syncUrl($target), ['overrides' => ['invoice.view' => 'grant']])
            ->assertRedirect(route('admin.users.show', $target))
            ->assertSessionHasErrors('overrides.invoice.view');

        $this->assertDatabaseCount('adminlte_permission_user', 0);
    }

    public function test_an_unknown_permission_name_is_rejected(): void
    {
        $target = $this->targetUser();

        $this->actingAs($this->authorizedAdmin())
            ->from(route('admin.users.show', $target))
            ->post($this->syncUrl($target), ['overrides' => ['billing.nope' => 'allow']])
            ->assertRedirect(route('admin.users.show', $target))
            ->assertSessionHasErrors('overrides');

        $this->assertDatabaseCount('adminlte_permission_user', 0);
    }

    public function test_a_user_without_the_user_management_permission_gets_403(): void
    {
        $actor = $this->panelUserWithoutPermission('users.view', 'users.edit');
        $target = $this->targetUser();

        $this->actingAs($actor)
            ->post($this->syncUrl($target), ['overrides' => ['invoice.view' => 'allow']])
            ->assertForbidden();

        $this->assertDatabaseCount('adminlte_permission_user', 0);
    }

    public function test_the_audit_row_records_the_applied_map(): void
    {
        $actor = $this->authorizedAdmin();
        $target = $this->targetUser();

        $this->actingAs($actor)->post($this->syncUrl($target), [
            'overrides' => [
                'invoice.view' => 'allow',
                'payment.view' => 'deny',
                'audit.view' => 'inherit',
            ],
        ])->assertRedirect();

        $this->assertDatabaseHas('activity_log', [
            'action' => 'user.permission_overrides_updated',
            'user_id' => $actor->id,
            'subject_type' => $target->getMorphClass(),
            'subject_id' => $target->id,
        ]);

        $log = ActivityLog::where('action', 'user.permission_overrides_updated')->sole();

        $this->assertSame($target->id, $log->metadata['user_id']);
        $this->assertSame(['invoice.view' => 'allow', 'payment.view' => 'deny'], $log->metadata['overrides']);
        $this->assertSame("Permission overrides updated for {$target->email}", $log->description);
    }
}
