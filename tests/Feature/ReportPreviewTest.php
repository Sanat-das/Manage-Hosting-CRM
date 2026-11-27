<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportPreviewTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create a panel user whose role grants exactly the given permissions.
     *
     * A non-admin role is used deliberately: the AdminLTE package's Gate::before
     * passes every ability for admins, which would hide a permission mismatch.
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsPermissionUser(array $permissions, string $roleName = 'support'): self
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);

        foreach ($permissions as $permission) {
            $model = Permission::firstOrCreate(['name' => $permission], ['label' => $permission]);
            $role->permissions()->syncWithoutDetaching([$model->id]);
        }

        $user = User::factory()->create();
        $user->assignRole($roleName);

        return $this->actingAs($user);
    }

    public function test_preview_renders_generated_html_for_user_with_permission(): void
    {
        $response = $this->actingAsPermissionUser(['reports.view'])->get('/admin/reports/preview');

        $response->assertOk()
            ->assertSee('Daily report preview');

        $this->assertStringContainsString('Daily Operations Report', $response->viewData('html'));
    }

    public function test_preview_returns_403_without_reports_view_permission(): void
    {
        $this->actingAsPermissionUser(['hosting.view'])->get('/admin/reports/preview')->assertForbidden();
    }

    public function test_support_role_sees_a_restricted_preview_while_admin_sees_the_full_one(): void
    {
        $supportHtml = $this->actingAsPermissionUser(['reports.view'], 'support')
            ->get('/admin/reports/preview')
            ->assertOk()
            ->assertSee('Daily report preview')
            ->viewData('html');

        $adminHtml = $this->actingAsPermissionUser(['reports.view'], 'admin')
            ->get('/admin/reports/preview')
            ->assertOk()
            ->viewData('html');

        $this->assertStringContainsString('Daily Operations Report', $supportHtml);
        $this->assertStringContainsString('New customers', $supportHtml);

        $this->assertStringNotContainsString('Revenue collected', $supportHtml);
        $this->assertStringNotContainsString('Daily revenue', $supportHtml);
        $this->assertStringNotContainsString('Billing', $supportHtml);
        $this->assertStringNotContainsString('View full reports', $supportHtml);

        $this->assertStringContainsString('Revenue collected', $adminHtml);
        $this->assertStringContainsString('Daily revenue', $adminHtml);
        $this->assertStringContainsString('Billing', $adminHtml);
        $this->assertStringContainsString('View full reports', $adminHtml);
    }
}
