<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use App\Services\Billing\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The granular billing permissions on the high-risk invoice actions.
 *
 * The AdminLTE package registers a Gate::before that answers true for every
 * ability when the user holds the admin role (see
 * vendor/colorlibhq/adminlte-laravel/src/AdminLteServiceProvider.php), so
 * enforcement is only observable on a non-admin role. The admin bypass is
 * asserted separately at the end; every other test runs as a non-admin.
 */
final class InvoiceGranularPermissionTest extends TestCase
{
    use RefreshDatabase;

    // ─── Paid-invoice settlement edit ─────────────────────────────

    public function test_a_settlement_edit_on_an_invoice_with_payments_needs_invoice_edit_paid(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertForbidden();

        $this->assertSame(1000.0, (float) $invoice->fresh()->total);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertRedirect();

        $this->assertSame(800.0, (float) $invoice->fresh()->total);
    }

    // ─── Customer transfer ────────────────────────────────────────

    public function test_a_customer_transfer_needs_invoice_change_customer(): void
    {
        $from = $this->customer();
        $to = $this->customer();
        $invoice = $this->billedInvoice($from, 1000.00);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->post(route('admin.invoices.transfer', $invoice), ['customer_id' => $to->id, 'reason' => 'Accounts merged'])
            ->assertForbidden();

        $this->assertSame($from->id, (int) $invoice->fresh()->customer_id);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.change_customer'])
            ->post(route('admin.invoices.transfer', $invoice), ['customer_id' => $to->id, 'reason' => 'Accounts merged'])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $this->assertSame($to->id, (int) $invoice->fresh()->customer_id);
    }

    // ─── Credit note ──────────────────────────────────────────────

    public function test_applying_a_credit_note_needs_invoice_credit_note(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $note = $this->issuedNote($invoice, BillingAdjustment::TYPE_CREDIT, 300.00);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->post(route('admin.invoices.adjustments.apply', [$invoice, $note]))
            ->assertForbidden();

        $this->assertSame(BillingAdjustment::STATUS_ISSUED, $note->fresh()->status);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.credit_note'])
            ->post(route('admin.invoices.adjustments.apply', [$invoice, $note]))
            ->assertRedirect();

        $this->assertSame(BillingAdjustment::STATUS_APPLIED, $note->fresh()->status);
    }

    // ─── Version restore ─────────────────────────────────────────

    public function test_restoring_a_version_needs_invoice_restore(): void
    {
        $invoice = $this->invoiceWithHistory();
        $version = $this->version($invoice, 1);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->post(route('admin.invoices.history.restore', [$invoice, $version]), ['reason' => 'Bring back the original'])
            ->assertForbidden();

        $this->assertSame('REF-CHANGED', $invoice->fresh()->reference);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.restore'])
            ->post(route('admin.invoices.history.restore', [$invoice, $version]), ['reason' => 'Bring back the original'])
            ->assertRedirect(route('admin.invoices.history', $invoice));

        $this->assertSame('REF-ORIGINAL', $invoice->fresh()->reference);
    }

    // ─── Statutory tax state (IRN) ────────────────────────────────

    public function test_recording_an_irn_needs_invoice_change_tax(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $payload = [
            'irn' => str_repeat('c', 64),
            'ack_no' => '112233445566778',
            'ack_date' => '2026-12-10 10:00:00',
            'qr_code' => 'QR-PAYLOAD',
        ];

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->post(route('admin.invoices.e-invoice', $invoice), $payload)
            ->assertForbidden();

        $this->assertNull($invoice->fresh()->irn);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.change_tax'])
            ->post(route('admin.invoices.e-invoice', $invoice), $payload)
            ->assertRedirect();

        $this->assertSame($payload['irn'], $invoice->fresh()->irn);
    }

    // ─── Per-user overrides ──────────────────────────────────────

    public function test_a_per_user_deny_override_beats_the_role_grant(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $this->actingAsUser(
            ['invoices.view', 'invoices.edit', 'invoice.edit_paid'],
            ['invoice.edit_paid' => 'deny'],
        )
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertForbidden();

        $this->assertSame(1000.0, (float) $invoice->fresh()->total);
    }

    public function test_a_per_user_allow_override_grants_an_ability_the_role_lacks(): void
    {
        $from = $this->customer();
        $to = $this->customer();
        $invoice = $this->billedInvoice($from, 1000.00);

        $this->actingAsUser(
            ['invoices.view', 'invoices.edit'],
            ['invoice.change_customer' => 'allow'],
        )
            ->post(route('admin.invoices.transfer', $invoice), ['customer_id' => $to->id, 'reason' => 'Accounts merged'])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $this->assertSame($to->id, (int) $invoice->fresh()->customer_id);
    }

    // ─── Admin superuser convention ─────────────────────────────

    /**
     * AdminLTE's Gate::before answers true for every ability of an admin-role
     * user, so the granular check never runs for admins. The admin role is
     * stripped to the coarse permissions here to prove the bypass comes from
     * the role, not from the granular catalog.
     */
    public function test_admin_role_users_still_pass_through_the_gate_before(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 600.00);

        $this->actingAsAdmin(['invoices.view', 'invoices.edit'])
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 800.00))
            ->assertRedirect();

        $this->assertSame(800.0, (float) $invoice->fresh()->total);
    }

    // ─── Helpers ────────────────────────────────────────────────

    /**
     * A non-admin panel user holding exactly the given role permissions.
     *
     * The admin role is deliberately avoided: its Gate::before bypass makes
     * every policy check pass. `viewer` is a panel role AdminMiddleware
     * admits, and its permission set is reset on each call so each gate is
     * exact.
     *
     * @param  array<int, string>  $permissions
     * @param  array<string, string>  $overrides  permission name => allow|deny
     */
    private function actingAsUser(array $permissions, array $overrides = []): self
    {
        $user = User::factory()->create();

        $role = Role::firstOrCreate(['name' => 'viewer'], ['label' => 'Viewer']);

        $permissionIds = array_map(
            static fn (string $name): int => Permission::firstOrCreate(
                ['name' => $name],
                ['label' => ucfirst(str_replace('.', ' ', $name))],
            )->id,
            $permissions,
        );

        $role->permissions()->sync($permissionIds);

        $user->assignRole('viewer');

        if ($overrides !== []) {
            $user->syncPermissionOverrides($overrides);
        }

        return $this->actingAs($user);
    }

    /**
     * An admin-role user whose role holds only the given permissions.
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsAdmin(array $permissions): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        $adminRole->permissions()->sync(
            Permission::whereIn('name', $permissions)->pluck('id')->all(),
        );

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function customer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'state_code' => '27',
            'status' => 'active',
        ]);
    }

    /**
     * An invoice raised through the billing engine, so its lines exist the
     * way the application writes them.
     */
    private function billedInvoice(Customer $customer, float $amount): Invoice
    {
        return app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => $amount,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount],
        ], '27');
    }

    private function pay(Invoice $invoice, float $amount): void
    {
        app(BillingService::class)->recordPayment($invoice->id, $amount, 'bank_transfer');
    }

    /**
     * @return array<string, mixed>
     */
    private function editPayload(Invoice $invoice, float $unitPrice): array
    {
        $line = $invoice->items()->orderBy('id')->firstOrFail();

        return [
            'status' => $invoice->status,
            'edit_reason' => 'Corrected the invoice amount',
            'items' => [
                ['id' => $line->id, 'description' => $line->description, 'quantity' => 1, 'unit_price' => $unitPrice],
            ],
        ];
    }

    private function issuedNote(Invoice $invoice, string $type, float $amount): BillingAdjustment
    {
        $service = app(BillingAdjustmentService::class);

        $note = $service->create($invoice, $type, [
            'adjustment_date' => '2026-05-10',
        ], [
            ['description' => 'Service credit', 'quantity' => 1, 'unit_price' => $amount],
        ]);

        return $service->issue($note);
    }

    /**
     * An invoice with a created version and one edited version: the reference
     * and the amounts changed, so version 1 has a real diff to restore.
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
}
