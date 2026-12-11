<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\FinancialPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The invoice-level round-off is an editable amount that participates in the
 * total (amount + tax - discount + round_off) without touching the tax base.
 *
 * It is part of the same arithmetic on create, on edit and in the impact
 * preview, an omitted field never zeroes the stored adjustment, and a GST-locked
 * invoice keeps its stated total.
 */
final class InvoiceRoundOffTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingAsEditor(array $permissions = ['invoices.view', 'invoices.create', 'invoices.edit']): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
            $adminRole->permissions()->syncWithoutDetaching($permission->id);
        }

        // The seeded admin role holds every permission, reopen included.
        // Strip it unless this test grants it, so the period gate is real.
        if (! in_array('accounting.reopen_period', $permissions, true)) {
            $reopen = Permission::where('name', 'accounting.reopen_period')->first();

            if ($reopen !== null) {
                $adminRole->permissions()->detach($reopen->id);
            }
        }

        $user->assignRole('admin');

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
     * An invoice raised through the billing engine, so its lines exist the
     * way the application writes them.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function billedInvoice(Customer $customer, float $amount, array $overrides = []): Invoice
    {
        return app(BillingService::class)->createWithItems(array_merge([
            'customer_id' => $customer->id,
            'amount' => $amount,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], $overrides), [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount],
        ], '27');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(Invoice $invoice, float $unitPrice, array $overrides = []): array
    {
        $line = $invoice->items()->orderBy('id')->firstOrFail();

        return array_merge([
            'status' => $invoice->status,
            'items' => [
                ['id' => $line->id, 'description' => $line->description, 'quantity' => 1, 'unit_price' => $unitPrice],
            ],
        ], $overrides);
    }

    private function pdf(Invoice $invoice): string
    {
        $fresh = $invoice->fresh();

        return view('admin.invoices.pdf', [
            'invoice' => $fresh,
            'gstBreakdown' => $fresh->gst_breakdown,
        ])->render();
    }

    public function test_create_with_a_round_off_adds_it_to_the_total_and_leaves_the_tax_alone(): void
    {
        $this->enableGst();
        $customer = $this->customer();

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'due_date' => now()->addDays(7)->toDateString(),
            'round_off' => 0.40,
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 1000.0],
            ],
        ])->assertRedirect();

        $invoice = Invoice::where('customer_id', $customer->id)->sole();

        // 18% intra-state on 1000 = 180: the round-off adjusts the payable
        // paisa only, never the tax base.
        $this->assertSame(180.0, (float) $invoice->tax);
        $this->assertSame(0.40, (float) $invoice->round_off);
        $this->assertSame(1180.40, (float) $invoice->total);
    }

    public function test_update_with_a_negative_round_off_adjusts_the_total_and_leaves_the_tax_alone(): void
    {
        $this->enableGst();
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1000.00, ['round_off' => -0.25]))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(180.0, (float) $invoice->tax);
        $this->assertSame(-0.25, (float) $invoice->round_off);
        $this->assertSame(1179.75, (float) $invoice->total);
    }

    public function test_omitting_the_round_off_on_update_keeps_the_stored_value(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00, ['round_off' => 0.40]);

        $this->assertSame(1000.40, (float) $invoice->total);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1000.00))
            ->assertRedirect();

        $invoice->refresh();

        // The omitted field is neither zeroed nor dropped from the total.
        $this->assertSame(0.40, (float) $invoice->round_off);
        $this->assertSame(1000.40, (float) $invoice->total);
    }

    public function test_the_impact_preview_includes_the_round_off_in_the_after_total(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1200.00, [
                'round_off' => 0.50,
                '_preview' => 1,
            ]))
            ->assertRedirect(route('admin.invoices.edit', $invoice))
            ->assertSessionHas('impact', function (array $impact): bool {
                return abs($impact['after']['total'] - 1200.50) < 0.001
                    && abs($impact['after']['tax'] - 0.0) < 0.001;
            });

        // A preview writes nothing.
        $this->assertSame(1000.0, (float) $invoice->fresh()->total);
        $this->assertSame(0.0, (float) $invoice->fresh()->round_off);
    }

    public function test_a_paid_invoice_edit_with_a_round_off_goes_through_settlement_and_keeps_the_payment_rows(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 1000.00, 'bank_transfer');

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);

        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $paymentAttributes = $payment->getAttributes();

        $this->actingAsEditor(['invoices.view', 'invoices.create', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1200.00, [
                'edit_reason' => 'Corrected the round-off',
                'round_off' => -0.25,
            ]))
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(-0.25, (float) $invoice->round_off);
        $this->assertSame(1199.75, (float) $invoice->total);
        $this->assertGreaterThanOrEqual(0.0, (float) $invoice->paid_amount);
        $this->assertLessThanOrEqual((float) $invoice->total, (float) $invoice->paid_amount);

        // The settlement reconciles the invoice; the money rows never move.
        $this->assertSame($paymentAttributes, $payment->fresh()->getAttributes());
    }

    public function test_a_paid_invoice_edit_with_only_a_round_off_takes_the_settlement_path_and_records_it(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 1000.00, 'bank_transfer');

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertSame(1000.0, (float) $invoice->total);

        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $paymentAttributes = $payment->getAttributes();

        // No items and no discount: the round-off alone is financial input, so
        // the edit must be reconciled against the payment already recorded.
        $this->actingAsEditor(['invoices.view', 'invoices.create', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), [
                'edit_reason' => 'Corrected the round-off',
                'round_off' => -0.25,
            ])
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(-0.25, (float) $invoice->round_off);
        $this->assertSame(999.75, (float) $invoice->total);
        $this->assertGreaterThanOrEqual(0.0, (float) $invoice->paid_amount);
        $this->assertLessThanOrEqual((float) $invoice->total, (float) $invoice->paid_amount);

        // The settlement reconciles the invoice; the money rows never move.
        $this->assertSame($paymentAttributes, $payment->fresh()->getAttributes());

        // The round-off is a tracked field, so the version diff states it.
        $version = InvoiceVersion::where('invoice_id', $invoice->id)->orderByDesc('version')->firstOrFail();

        $this->assertArrayHasKey('invoice.round_off', $version->changed_fields);
    }

    public function test_a_paid_invoice_edit_with_only_a_round_off_and_no_reason_is_rejected(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 1000.00, 'bank_transfer');

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);

        $this->actingAsEditor(['invoices.view', 'invoices.create', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), ['round_off' => -0.25])
            ->assertSessionHasErrors([
                'edit_reason' => 'A reason is required when changing an invoice with payments.',
            ]);

        $invoice->refresh();

        // The rejected edit wrote nothing.
        $this->assertSame(0.0, (float) $invoice->round_off);
        $this->assertSame(1000.0, (float) $invoice->total);
        $this->assertSame(1000.0, (float) $invoice->paid_amount);
    }

    public function test_a_round_off_only_edit_in_a_locked_period_is_rejected(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00, ['invoice_date' => '2026-05-10']);

        app(BillingService::class)->recordPayment($invoice->id, 1000.00, 'bank_transfer');

        $invoice->refresh();

        // A paid invoice accepts a round-off-only payload (items are optional).
        $locked = FinancialPeriod::create([
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => FinancialPeriod::STATUS_LOCKED,
        ]);

        $this->actingAsEditor(['invoices.view', 'invoices.create', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), ['round_off' => -0.25])
            ->assertSessionHasErrors([
                'period' => app(FinancialPeriodService::class)->lockedMessage($locked),
            ]);

        $invoice->refresh();

        $this->assertSame(0.0, (float) $invoice->round_off);
        $this->assertSame(1000.0, (float) $invoice->total);
    }

    public function test_a_paid_invoice_round_off_edit_with_a_reason_still_succeeds(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 1000.00, 'bank_transfer');

        $invoice->refresh();

        // The reason satisfies the guard: a round-off edit is not over-blocked.
        $this->actingAsEditor(['invoices.view', 'invoices.create', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), [
                'edit_reason' => 'Corrected the round-off',
                'round_off' => 0.20,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(0.20, (float) $invoice->round_off);
        $this->assertSame(1000.20, (float) $invoice->total);
    }

    public function test_a_gst_locked_invoice_ignores_a_posted_round_off(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $invoice->update([
            'irn' => str_repeat('a', 64),
            'irn_status' => 'generated',
            'ack_no' => '112233445566778',
            'ack_date' => now(),
            'irn_generated_at' => now(),
        ]);

        $totalBefore = (float) $invoice->total;

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), ['round_off' => 5.00])
            ->assertRedirect();

        $invoice->refresh();

        $this->assertSame(0.0, (float) $invoice->round_off);
        $this->assertSame($totalBefore, (float) $invoice->total);
    }

    public function test_a_non_numeric_round_off_is_a_validation_error(): void
    {
        $customer = $this->customer();

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'due_date' => now()->addDays(7)->toDateString(),
            'round_off' => 'not-a-number',
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertSessionHasErrors('round_off');

        $this->assertSame(0, Invoice::count());
    }

    public function test_the_create_page_offers_the_round_off_field(): void
    {
        $this->actingAsEditor()
            ->get(route('admin.invoices.create'))
            ->assertOk()
            ->assertSee('name="round_off"', false);
    }

    public function test_the_edit_page_offers_the_round_off_field_only_when_the_amounts_are_editable(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->get(route('admin.invoices.edit', $invoice))
            ->assertOk()
            ->assertSee('name="round_off"', false);

        // An IRN locks the amounts by statutory reporting: the round-off is an
        // amount, so the document-only form does not offer it.
        $invoice->update([
            'irn' => str_repeat('a', 64),
            'irn_status' => 'generated',
            'ack_no' => '112233445566778',
            'ack_date' => now(),
            'irn_generated_at' => now(),
        ]);

        $this->actingAsEditor()
            ->get(route('admin.invoices.edit', $invoice->fresh()))
            ->assertOk()
            ->assertDontSee('name="round_off"', false);
    }

    public function test_the_show_page_states_a_signed_round_off_only_when_it_is_not_zero(): void
    {
        $customer = $this->customer();
        $withRoundOff = $this->billedInvoice($customer, 1000.00, ['round_off' => -0.25]);
        $withoutRoundOff = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->get(route('admin.invoices.show', $withRoundOff))
            ->assertOk()
            ->assertSeeText('Round off')
            ->assertSeeText('-₹0.25');

        $this->actingAsEditor()
            ->get(route('admin.invoices.show', $withoutRoundOff))
            ->assertOk()
            ->assertDontSeeText('Round off');
    }

    public function test_the_pdf_states_a_signed_round_off_only_when_it_is_not_zero(): void
    {
        $customer = $this->customer();
        $withRoundOff = $this->billedInvoice($customer, 1000.00, ['round_off' => 0.40]);
        $withoutRoundOff = $this->billedInvoice($customer, 1000.00);

        $pdf = $this->pdf($withRoundOff);

        $this->assertStringContainsString('Round off', $pdf);
        $this->assertStringContainsString('+₹0.40', $pdf);

        $this->assertStringNotContainsString('Round off', $this->pdf($withoutRoundOff));
    }
}
