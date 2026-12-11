<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Per-line GST rate override.
 *
 * A line carrying tax_rate_override is taxed at exactly that rate (split
 * CGST/SGST intra-state, IGST inter-state); 0 is a valid override and fully
 * exempts the line; null falls back to the automatic rate. An edit keeps the
 * stored override unless it is explicitly cleared, and the override is part
 * of the version history and the impact preview.
 */
class InvoiceTaxOverrideTest extends TestCase
{
    use RefreshDatabase;

    private function billing(): BillingService
    {
        return app(BillingService::class);
    }

    private function actingAsEditor()
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $view = Permission::firstOrCreate(['name' => 'invoices.view'], ['label' => 'View Invoices']);
        $create = Permission::firstOrCreate(['name' => 'invoices.create'], ['label' => 'Create Invoices']);
        $edit = Permission::firstOrCreate(['name' => 'invoices.edit'], ['label' => 'Edit Invoices']);
        $adminRole->permissions()->syncWithoutDetaching([$view->id, $create->id, $edit->id]);

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function customer(string $stateCode = '27'): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'state_code' => $stateCode,
            'status' => 'active',
        ]);
    }

    private function enableGst(): void
    {
        GstSetting::firstOrNew([])->fill([
            'legal_name' => 'Acme Hosting Pvt Ltd',
            'state_code' => '27',
            'state_name' => 'Maharashtra',
            'cgst_rate' => 9.00,
            'sgst_rate' => 9.00,
            'igst_rate' => 18.00,
            'enabled' => true,
            'tax_mode' => 'global',
        ])->save();
    }

    /**
     * One line: 1000 of hosting, with whatever the test overrides.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function line(array $overrides = []): array
    {
        return array_merge([
            'description' => 'Hosting',
            'quantity' => 1,
            'unit_price' => 1000.0,
            'total' => 1000.0,
        ], $overrides);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function createInvoice(Customer $customer, array $items, float $amount = 1000.0, string $stateCode = '27'): Invoice
    {
        return $this->billing()->createWithItems([
            'customer_id' => $customer->id,
            'amount' => $amount,
            'status' => 'draft',
            'due_date' => now()->addDays(7)->toDateString(),
        ], $items, $stateCode);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function updateInvoice(Invoice $invoice, array $items, float $amount = 1000.0, string $stateCode = '27'): Invoice
    {
        return $this->billing()->updateWithItems($invoice, [
            'amount' => $amount,
            'status' => 'draft',
            'due_date' => $invoice->due_date?->toDateString() ?? now()->addDays(7)->toDateString(),
        ], $items, $stateCode);
    }

    /**
     * A non-admin panel user holding exactly the given permissions.
     *
     * The admin role is deliberately avoided: AdminLTE's Gate::before answers
     * true for every ability when the user holds it, so enforcement is only
     * observable on another role.
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsUser(array $permissions): self
    {
        $user = User::factory()->create();

        $role = Role::firstOrCreate(['name' => 'viewer'], ['label' => 'Viewer']);

        $role->permissions()->sync(array_map(
            static fn (string $name): int => Permission::firstOrCreate(
                ['name' => $name],
                ['label' => ucfirst(str_replace('.', ' ', $name))],
            )->id,
            $permissions,
        ));

        $user->assignRole('viewer');

        return $this->actingAs($user);
    }

    /**
     * The admin update payload for an invoice's single stored line.
     *
     * @param  array<string, mixed>  $overrides  Posted line fields, e.g. tax_rate_override.
     * @return array<string, mixed>
     */
    private function updatePayload(Invoice $invoice, array $overrides = []): array
    {
        $line = $invoice->items()->orderBy('id')->firstOrFail();

        return [
            'status' => $invoice->status,
            'items' => [
                array_merge([
                    'id' => $line->id,
                    'description' => $line->description,
                    'quantity' => 1,
                    'unit_price' => (float) $line->unit_price,
                ], $overrides),
            ],
        ];
    }

    public function test_intra_state_override_splits_into_cgst_and_sgst(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);

        $item = $invoice->items()->sole();

        $this->assertSame(5.0, (float) $item->gst_rate);
        $this->assertSame(2.5, (float) $item->cgst_rate);
        $this->assertSame(2.5, (float) $item->sgst_rate);
        $this->assertSame(25.0, (float) $item->cgst_amount);
        $this->assertSame(25.0, (float) $item->sgst_amount);
        $this->assertNull($item->igst_rate);
        $this->assertSame(0.0, (float) $item->igst_amount);

        // 5% of the line, summed by the engine.
        $this->assertSame(50.0, (float) $invoice->tax);
    }

    public function test_inter_state_override_uses_igst(): void
    {
        $this->enableGst();
        $customer = $this->customer('06');

        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 12])], 1000.0, '06');

        $item = $invoice->items()->sole();

        $this->assertSame(12.0, (float) $item->igst_rate);
        $this->assertSame(120.0, (float) $item->igst_amount);
        $this->assertNull($item->cgst_rate);
        $this->assertNull($item->sgst_rate);
        $this->assertSame(0.0, (float) $item->cgst_amount);
        $this->assertSame(0.0, (float) $item->sgst_amount);
        $this->assertSame(120.0, (float) $invoice->tax);
    }

    public function test_zero_override_exempts_the_line(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 0])]);

        $item = $invoice->items()->sole();

        $this->assertFalse((bool) $item->gst_enabled);
        $this->assertSame(0.0, (float) $item->gst_rate);
        $this->assertSame(0.0, (float) $invoice->tax);
        $this->assertSame(0.0, (float) $invoice->cgst_amount);
        $this->assertSame(0.0, (float) $invoice->sgst_amount);
    }

    public function test_the_company_gst_switch_wins_over_the_override(): void
    {
        $customer = $this->customer('27');

        // GST is off: an 18% override must not tax the line.
        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 18])]);

        $item = $invoice->items()->sole();

        $this->assertFalse((bool) $item->gst_enabled);
        $this->assertSame(0.0, (float) $invoice->tax);
        $this->assertSame(0.0, (float) $invoice->cgst_amount);
        $this->assertSame(0.0, (float) $invoice->sgst_amount);

        // The same override applies once GST is enabled.
        $this->enableGst();

        $this->updateInvoice($invoice->fresh(), [$this->line([
            'id' => $item->id,
            'tax_rate_override' => 18,
        ])]);

        $item = $invoice->fresh()->items()->sole();

        $this->assertTrue((bool) $item->gst_enabled);
        $this->assertSame(18.0, (float) $item->gst_rate);
        $this->assertSame(180.0, (float) $invoice->fresh()->tax);
    }

    public function test_clearing_the_override_restores_the_automatic_rate(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);
        $line = $invoice->items()->sole();

        // An empty posted value arrives as null: an explicit clear.
        $this->updateInvoice($invoice, [$this->line([
            'id' => $line->id,
            'tax_rate_override' => null,
        ])]);

        $item = $invoice->fresh()->items()->sole();

        $this->assertNull($item->tax_rate_override);
        $this->assertSame(18.0, (float) $item->gst_rate);
        $this->assertSame(9.0, (float) $item->cgst_rate);
        $this->assertSame(9.0, (float) $item->sgst_rate);
    }

    public function test_omitting_the_override_keeps_the_stored_rate(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);
        $line = $invoice->items()->sole();

        $this->updateInvoice($invoice, [$this->line(['id' => $line->id])]);

        $item = $invoice->fresh()->items()->sole();

        $this->assertSame(5.0, (float) $item->tax_rate_override);
        $this->assertSame(5.0, (float) $item->gst_rate);
        $this->assertSame(2.5, (float) $item->cgst_rate);
    }

    public function test_override_above_100_fails_validation(): void
    {
        $customer = $this->customer();

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'due_date' => now()->addDays(7)->toDateString(),
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0, 'tax_rate_override' => 150],
            ],
        ])->assertSessionHasErrors('items.0.tax_rate_override');

        $this->assertSame(0, Invoice::count());

        $invoice = $this->createInvoice($customer, [$this->line()]);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), [
            'status' => 'draft',
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 1000.0, 'tax_rate_override' => 150],
            ],
        ])->assertSessionHasErrors('items.0.tax_rate_override');
    }

    public function test_invoice_total_reflects_the_override(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [
            $this->line(['tax_rate_override' => 5]),
            $this->line(['description' => 'Support']),
        ], 2000.0);

        // 5% on the overridden line (50) + 18% on the automatic line (180).
        $this->assertSame(230.0, (float) $invoice->tax);
        $this->assertSame(2230.0, (float) $invoice->total);
    }

    public function test_version_history_tracks_the_override(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);
        $line = $invoice->items()->sole();

        $this->updateInvoice($invoice, [$this->line([
            'id' => $line->id,
            'tax_rate_override' => 12,
        ])]);

        $updated = $invoice->fresh();
        $newLineId = $updated->items()->sole()->id;

        $version = InvoiceVersion::where('invoice_id', $updated->id)->orderByDesc('version')->first();

        $this->assertNotNull($version);
        $this->assertArrayHasKey('items.'.$newLineId.'.tax_rate_override', $version->changed_fields);
        $this->assertSame(12.0, (float) $version->changed_fields['items.'.$newLineId.'.tax_rate_override']['after']);
    }

    public function test_preview_reflects_the_override(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');

        $invoice = $this->createInvoice($customer, [$this->line()]);

        $preview = $this->billing()->previewWithItems($invoice, [
            'amount' => 1000.0,
            'status' => 'draft',
            'due_date' => now()->addDays(7)->toDateString(),
        ], [$this->line(['tax_rate_override' => 5])], '27');

        // The stored line is taxed at 18% (180); the previewed one at 5% (50).
        $this->assertSame(180.0, $preview['before']['tax']);
        $this->assertSame(50.0, $preview['after']['tax']);
        $this->assertSame(1050.0, $preview['after']['total']);
    }

    public function test_changing_a_line_override_through_the_admin_update_needs_invoice_change_tax(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');
        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->put(route('admin.invoices.update', $invoice), $this->updatePayload($invoice, ['tax_rate_override' => 12]))
            ->assertForbidden();

        $this->assertSame(5.0, (float) $invoice->fresh()->items()->sole()->tax_rate_override);

        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.change_tax'])
            ->put(route('admin.invoices.update', $invoice), $this->updatePayload($invoice, ['tax_rate_override' => 12]))
            ->assertRedirect();

        $item = $invoice->fresh()->items()->sole();

        $this->assertSame(12.0, (float) $item->tax_rate_override);
        $this->assertSame(12.0, (float) $item->gst_rate);
    }

    public function test_reposting_the_same_override_needs_no_change_tax_permission(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');
        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);

        // The edit form posts every line's override back; the same value is
        // not a tax change, so a plain editor may save.
        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->put(route('admin.invoices.update', $invoice), $this->updatePayload($invoice, ['tax_rate_override' => 5]))
            ->assertRedirect();

        $item = $invoice->fresh()->items()->sole();

        $this->assertSame(5.0, (float) $item->tax_rate_override);
        $this->assertSame(5.0, (float) $item->gst_rate);
    }

    public function test_the_override_input_is_offered_on_the_create_and_editable_edit_forms_only(): void
    {
        $customer = $this->customer('27');
        $invoice = $this->createInvoice($customer, [$this->line()]);

        $this->actingAsUser(['invoices.view', 'invoices.create'])
            ->get(route('admin.invoices.create'))
            ->assertOk()
            ->assertSee('items[0][tax_rate_override]', false);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->get(route('admin.invoices.edit', $invoice))
            ->assertOk()
            ->assertSee('items[0][tax_rate_override]', false)
            ->assertSee('Leave blank to use the product/global GST rate.');

        // An IRN locks the tax fields: the document-only form has no line inputs.
        $invoice->update(['irn' => str_repeat('a', 64), 'irn_status' => 'generated']);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->get(route('admin.invoices.edit', $invoice->fresh()))
            ->assertOk()
            ->assertDontSee('items[0][tax_rate_override]', false);

        // A terminal invoice is locked the same way.
        $terminal = $this->createInvoice($customer, [$this->line()]);
        $terminal->update(['status' => Invoice::STATUS_REFUNDED]);

        $this->actingAsUser(['invoices.view', 'invoices.edit'])
            ->get(route('admin.invoices.edit', $terminal->fresh()))
            ->assertOk()
            ->assertDontSee('items[0][tax_rate_override]', false);
    }

    public function test_clearing_the_override_through_the_admin_update_restores_the_automatic_rate(): void
    {
        $this->enableGst();
        $customer = $this->customer('27');
        $invoice = $this->createInvoice($customer, [$this->line(['tax_rate_override' => 5])]);

        // An empty field arrives as null: an explicit clear.
        $this->actingAsUser(['invoices.view', 'invoices.edit', 'invoice.change_tax'])
            ->put(route('admin.invoices.update', $invoice), $this->updatePayload($invoice, ['tax_rate_override' => '']))
            ->assertRedirect();

        $item = $invoice->fresh()->items()->sole();

        $this->assertNull($item->tax_rate_override);
        $this->assertSame(18.0, (float) $item->gst_rate);
        $this->assertSame(9.0, (float) $item->cgst_rate);
        $this->assertSame(9.0, (float) $item->sgst_rate);
    }
}
