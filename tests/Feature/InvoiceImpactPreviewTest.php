<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Preview impact" computes the financial effect of a pending invoice edit and
 * shows it on the edit page, without writing anything: no invoice change, no
 * version, no payment, allocation or wallet row. Errors the real save would
 * hit (GST-locked fields, discount ceiling, locked financial period) are
 * reported instead of an impact.
 */
final class InvoiceImpactPreviewTest extends TestCase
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
        // Strip it unless the test grants it, so the period gate is real.
        if (! in_array('accounting.reopen_period', $permissions, true)) {
            $reopen = Permission::where('name', 'accounting.reopen_period')->first();

            if ($reopen !== null) {
                $adminRole->permissions()->detach($reopen->id);
            }
        }

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function customer(float $credit = 0.0): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'state_code' => '27',
            'status' => 'active',
            'credit' => $credit,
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
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(Invoice $invoice, float $unitPrice, array $overrides = []): array
    {
        $line = $invoice->items()->orderBy('id')->firstOrFail();

        return array_merge([
            'status' => $invoice->status,
            'edit_reason' => 'Corrected the invoice amount',
            'items' => [
                ['id' => $line->id, 'description' => $line->description, 'quantity' => 1, 'unit_price' => $unitPrice],
            ],
        ], $overrides);
    }

    public function test_previewing_an_increase_on_an_unpaid_invoice_shows_a_higher_total_and_writes_nothing(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $totalBefore = (float) $invoice->total;
        $updatedAtBefore = $invoice->updated_at?->toDateTimeString();
        $versionsBefore = InvoiceVersion::where('invoice_id', $invoice->id)->count();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1200.00, ['_preview' => 1]))
            ->assertRedirect(route('admin.invoices.edit', $invoice))
            ->assertSessionHas('impact', function (array $impact): bool {
                return $impact['after']['total'] > $impact['before']['total'];
            });

        $invoice->refresh();

        $this->assertSame($totalBefore, (float) $invoice->total);
        $this->assertSame($updatedAtBefore, $invoice->updated_at?->toDateTimeString());
        $this->assertSame($versionsBefore, InvoiceVersion::where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame(0, CustomerWallet::count());
    }

    public function test_previewing_a_decrease_on_a_paid_invoice_projects_released_credit_and_writes_nothing(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);
        $this->pay($invoice, 1000.00);

        $invoice->refresh();
        $creditBefore = (float) $customer->fresh()->credit;
        $paymentsBefore = Payment::count();
        $allocationsBefore = PaymentAllocation::count();
        $walletBefore = CustomerWallet::count();
        $versionsBefore = InvoiceVersion::where('invoice_id', $invoice->id)->count();

        $this->actingAsEditor(['invoices.view', 'invoices.edit', 'invoice.edit_paid'])
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 800.00, ['_preview' => 1]))
            ->assertRedirect(route('admin.invoices.edit', $invoice))
            ->assertSessionHas('impact', function (array $impact): bool {
                return $impact['after']['paid'] < $impact['before']['paid']
                    && $impact['after']['customer_credit'] > 0;
            });

        $this->assertSame($paymentsBefore, Payment::count());
        $this->assertSame($allocationsBefore, PaymentAllocation::count());
        $this->assertSame($walletBefore, CustomerWallet::count());
        $this->assertSame($versionsBefore, InvoiceVersion::where('invoice_id', $invoice->id)->count());
        $this->assertEqualsWithDelta($creditBefore, (float) $customer->fresh()->credit, 0.001);
        $this->assertSame(1000.0, (float) $invoice->fresh()->total);
    }

    public function test_preview_on_an_irn_generated_invoice_posting_items_returns_the_gst_error(): void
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

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 1200.00, ['_preview' => 1]))
            ->assertSessionHasErrors('gst')
            ->assertSessionMissing('impact');
    }

    public function test_preview_with_a_discount_larger_than_the_amount_returns_the_discount_error(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1000.00, ['discount' => 1500, '_preview' => 1]))
            ->assertSessionHasErrors('discount')
            ->assertSessionMissing('impact');
    }

    public function test_preview_on_a_locked_financial_period_returns_the_period_error(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $date = $invoice->invoice_date ?? $invoice->created_at;

        FinancialPeriod::create([
            'name' => 'Test period',
            'start_date' => $date->copy()->startOfMonth()->toDateString(),
            'end_date' => $date->copy()->endOfMonth()->toDateString(),
            'status' => FinancialPeriod::STATUS_LOCKED,
        ]);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1200.00, ['_preview' => 1]))
            ->assertSessionHasErrors('period')
            ->assertSessionMissing('impact');
    }

    public function test_the_edit_page_renders_the_impact_panel_after_a_preview(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->followingRedirects()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1200.00, ['_preview' => 1]))
            ->assertOk()
            ->assertSee('Impact preview - nothing saved yet')
            ->assertSee('Nothing has been saved. Review the numbers, then press Save Changes.');
    }

    public function test_a_normal_save_after_a_preview_still_updates_the_invoice(): void
    {
        $customer = $this->customer();
        $invoice = $this->billedInvoice($customer, 1000.00);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, 1200.00, ['_preview' => 1]))
            ->assertRedirect(route('admin.invoices.edit', $invoice));

        $this->assertSame(1000.0, (float) $invoice->fresh()->total);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice->fresh(), 1200.00))
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $this->assertSame(1200.0, (float) $invoice->fresh()->total);
    }
}
