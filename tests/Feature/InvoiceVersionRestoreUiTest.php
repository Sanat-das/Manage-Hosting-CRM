<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceVersionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The review-then-apply restore screen: the preview shows the before/after
 * diff and the blockers, and the POST applies the version as a new version.
 * Versions are built through the billing engine, as in InvoiceVersionHistoryTest.
 */
final class InvoiceVersionRestoreUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_preview_shows_a_changed_document_field_with_its_before_and_after_values(): void
    {
        $invoice = $this->invoiceWithHistory();

        $response = $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->get(route('admin.invoices.history.restore.preview', [$invoice, $this->version($invoice, 1)]));

        $response->assertOk();
        $response->assertSeeText('Restore version 1');
        $response->assertSeeText('Reference');
        $response->assertSeeText('REF-CHANGED');
        $response->assertSeeText('REF-ORIGINAL');
    }

    public function test_posting_a_reason_restores_the_document_and_records_a_restored_version(): void
    {
        $invoice = $this->invoiceWithHistory();
        $target = $this->version($invoice, 1);

        $response = $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->post(route('admin.invoices.history.restore', [$invoice, $target]), [
                'reason' => 'Bring back the original reference',
            ]);

        $response->assertRedirect(route('admin.invoices.history', $invoice));
        $response->assertSessionHas('success', 'Version 1 restored into a new version.');

        $restored = $this->latestVersion($invoice);

        $this->assertSame('REF-ORIGINAL', $invoice->fresh()->reference);
        $this->assertSame(InvoiceVersionRecorder::TYPE_RESTORED, $restored->change_type);
        $this->assertSame((int) $target->id, (int) $restored->restored_from_version_id);
        $this->assertSame('Bring back the original reference', $restored->reason);
    }

    public function test_posting_restore_amounts_restores_the_amount_fields_and_lines(): void
    {
        $invoice = $this->invoiceWithHistory();
        $target = $this->version($invoice, 1);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->post(route('admin.invoices.history.restore', [$invoice, $target]), [
                'restore_amounts' => '1',
                'reason' => 'Bring back the original amount',
            ])
            ->assertRedirect(route('admin.invoices.history', $invoice));

        $invoice = $invoice->fresh();

        $this->assertSame(0.0, (float) $invoice->discount);
        $this->assertSame(100.0, (float) $invoice->total);
        $this->assertSame(100.0, (float) $invoice->items()->sole()->total);
        $this->assertSame(1, (int) $invoice->items()->sole()->quantity);
        $this->assertSame(InvoiceVersionRecorder::TYPE_RESTORED, $this->latestVersion($invoice)->change_type);
    }

    public function test_a_user_without_the_edit_permission_is_forbidden_on_preview_and_post(): void
    {
        $invoice = $this->invoiceWithHistory();
        $target = $this->version($invoice, 1);

        $this->actingAsUser(['invoices.view'])
            ->get(route('admin.invoices.history.restore.preview', [$invoice, $target]))
            ->assertForbidden();

        $this->actingAsUser(['invoices.view'])
            ->post(route('admin.invoices.history.restore', [$invoice, $target]), ['reason' => 'Nope'])
            ->assertForbidden();
    }

    public function test_a_version_belonging_to_another_invoice_returns_404(): void
    {
        $invoice = $this->invoiceWithHistory();
        $foreign = $this->version($this->invoiceWithHistory(), 1);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->get(route('admin.invoices.history.restore.preview', [$invoice, $foreign]))
            ->assertNotFound();

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->post(route('admin.invoices.history.restore', [$invoice, $foreign]), ['reason' => 'Nope'])
            ->assertNotFound();
    }

    public function test_a_missing_reason_is_reported_and_changes_nothing(): void
    {
        $invoice = $this->invoiceWithHistory();
        $target = $this->version($invoice, 1);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->from(route('admin.invoices.history.restore.preview', [$invoice, $target]))
            ->post(route('admin.invoices.history.restore', [$invoice, $target]))
            ->assertRedirect(route('admin.invoices.history.restore.preview', [$invoice, $target]))
            ->assertSessionHasErrors('reason');

        $this->assertSame(2, InvoiceVersion::where('invoice_id', $invoice->id)->count());
    }

    public function test_the_latest_version_shows_its_blocker_and_no_restore_form(): void
    {
        $invoice = $this->invoiceWithHistory();

        $response = $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->get(route('admin.invoices.history.restore.preview', [$invoice, $this->version($invoice, 2)]));

        $response->assertOk();
        $response->assertSeeText('This is already the current version.');
        $response->assertDontSee('Restore as a new version');
        $response->assertDontSee('name="reason"', false);
    }

    public function test_the_history_page_hides_the_restore_link_without_the_edit_permission(): void
    {
        $invoice = $this->invoiceWithHistory();
        $restoreUrl = route('admin.invoices.history.restore.preview', [$invoice, $this->version($invoice, 1)]);

        $this->actingAsUser(['invoices.view'])
            ->get(route('admin.invoices.history', $invoice))
            ->assertOk()
            ->assertDontSee($restoreUrl, false);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->get(route('admin.invoices.history', $invoice))
            ->assertOk()
            ->assertSee($restoreUrl, false);
    }

    /**
     * An invoice with a created version and one edited version: the reference
     * and the amounts changed, so both groups have a real diff to restore.
     */
    private function invoiceWithHistory(): Invoice
    {
        $invoice = app(BillingService::class)->createWithItems([
            'customer_id' => $this->customer()->id,
            'amount' => 100.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => now()->addDays(7)->toDateString(),
            'reference' => 'REF-ORIGINAL',
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.00, 'total' => 100.00],
        ]);

        app(BillingService::class)->updateWithItems($invoice, [
            'amount' => 500.00,
            'status' => Invoice::STATUS_SENT,
            'due_date' => $invoice->due_date->toDateString(),
            'reference' => 'REF-CHANGED',
            'discount' => 20.00,
        ], [
            ['id' => $invoice->items()->sole()->id, 'description' => 'Managed hosting', 'quantity' => 2, 'unit_price' => 250.00],
        ], null, 'Corrected the reference and the amount');

        return $invoice->fresh();
    }

    private function version(Invoice $invoice, int $version): InvoiceVersion
    {
        return InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->where('version', $version)
            ->firstOrFail();
    }

    private function latestVersion(Invoice $invoice): InvoiceVersion
    {
        return InvoiceVersion::query()
            ->where('invoice_id', $invoice->id)
            ->orderByDesc('version')
            ->firstOrFail();
    }

    /**
     * A panel user holding exactly the given permissions.
     *
     * The seeded viewer role already carries invoices.view, so the role's
     * permissions are reset to the requested set to keep each test exact.
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsUser(array $permissions): self
    {
        $user = User::factory()->create();

        $role = Role::firstOrCreate(['name' => 'viewer'], ['label' => 'Viewer']);

        $permissionIds = [];

        foreach ($permissions as $name) {
            $permissionIds[] = Permission::firstOrCreate(
                ['name' => $name],
                ['label' => ucfirst(str_replace('.', ' ', $name))],
            )->id;
        }

        $role->permissions()->sync($permissionIds);

        $user->assignRole('viewer');

        return $this->actingAs($user);
    }

    private function customer(): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'state_code' => '27',
            'status' => 'active',
        ]);
    }
}
