<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The credit/debit note workflow on the admin invoice page (billing slice 6c).
 *
 * Covers the create form, drafting a note from it, issuing and applying
 * through the invoice routes, the note list on the show page, and the
 * authorization and ownership guards around every action.
 */
final class InvoiceAdjustmentUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_with_invoices_edit_can_open_the_create_page_and_sees_the_form_fields(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);

        $response = $this->actingAs($this->admin())->get(route('admin.invoices.adjustments.create', $invoice));

        $response->assertOk();
        $response->assertSee($invoice->invoice_no);
        $response->assertSee('name="type"', false);
        $response->assertSee('name="adjustment_date"', false);
        $response->assertSee('name="reason"', false);
        $response->assertSee('name="items[0][description]"', false);
        $response->assertSee('name="items[0][hsn_sac_code]"', false);
        $response->assertSee('name="items[0][quantity]"', false);
        $response->assertSee('name="items[0][unit_price]"', false);
        $response->assertSee(route('admin.invoices.adjustments.store', $invoice), false);
    }

    public function test_store_creates_a_draft_note_with_its_items_and_computed_gst(): void
    {
        $this->enableGst();

        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000, ['place_of_supply_code' => '27']);

        $response = $this->actingAs($this->admin())->post(route('admin.invoices.adjustments.store', $invoice), [
            'type' => 'credit',
            'adjustment_date' => '2026-05-10',
            'reason' => 'Service downtime',
            'items' => [
                ['description' => 'Hosting - October', 'hsn_sac_code' => '998314', 'quantity' => 2, 'unit_price' => 500],
            ],
        ]);

        $response->assertRedirect(route('admin.invoices.show', ['invoice' => $invoice, 'tab' => 'adjustments']));
        $response->assertSessionHas('success');

        $note = BillingAdjustment::query()->sole();

        $this->assertSame(BillingAdjustment::TYPE_CREDIT, $note->type);
        $this->assertSame($invoice->id, $note->invoice_id);
        $this->assertSame($customer->id, $note->customer_id);
        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->status);
        $this->assertSame('Service downtime', $note->reason);
        $this->assertSame('2026-05-10', $note->adjustment_date->toDateString());

        // 2 × 500 = 1000, plus 18% intra-state GST.
        $this->assertSame(1000.0, (float) $note->subtotal);
        $this->assertSame(90.0, (float) $note->cgst_amount);
        $this->assertSame(90.0, (float) $note->sgst_amount);
        $this->assertSame(180.0, (float) $note->tax);
        $this->assertSame(1180.0, (float) $note->total);

        $line = $note->items()->sole();

        $this->assertSame('Hosting - October', $line->description);
        $this->assertSame('998314', $line->hsn_sac_code);
        $this->assertSame(2, (int) $line->quantity);
        $this->assertSame(500.0, (float) $line->unit_price);
        $this->assertSame(1000.0, (float) $line->total);

        $this->assertDatabaseHas('billing_adjustments', [
            'id' => $note->id,
            'type' => 'credit',
            'status' => 'draft',
        ]);
    }

    public function test_a_service_rejection_comes_back_as_a_validation_error(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000, ['status' => Invoice::STATUS_VOID]);

        $response = $this->actingAs($this->admin())->from(route('admin.invoices.adjustments.create', $invoice))
            ->post(route('admin.invoices.adjustments.store', $invoice), [
                'type' => 'credit',
                'items' => [
                    ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100],
                ],
            ]);

        $response->assertRedirect(route('admin.invoices.adjustments.create', $invoice));
        $response->assertSessionHasErrors('invoice');
        $this->assertSame(0, BillingAdjustment::query()->count());
    }

    public function test_issue_assigns_the_credit_note_number(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);
        $note = $this->draftNote($invoice);

        $this->actingAs($this->admin())
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.adjustments.issue', [$invoice, $note]))
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHas('success');

        $note->refresh();

        $this->assertSame(BillingAdjustment::STATUS_ISSUED, $note->status);
        $this->assertStringStartsWith('CN-', (string) $note->adjustment_no);
        $this->assertNotNull($note->issued_at);
    }

    public function test_apply_on_a_credit_note_updates_the_note_and_reduces_the_invoice_due(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);
        $note = $this->issuedNote($invoice, BillingAdjustment::TYPE_CREDIT, 300);

        $this->actingAs($this->admin())
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.adjustments.apply', [$invoice, $note]))
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHas('success');

        $note->refresh();
        $invoice->refresh();

        $this->assertSame(BillingAdjustment::STATUS_APPLIED, $note->status);
        $this->assertNotNull($note->applied_at);
        $this->assertSame(300.0, (float) $note->receivable_reduction);
        $this->assertSame(0.0, (float) $note->wallet_credit);
        $this->assertSame(300.0, (float) $invoice->paid_amount);
        $this->assertSame(700.0, $invoice->dueAmount());
    }

    public function test_apply_on_a_debit_note_creates_the_linked_supplementary_invoice(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);
        $note = $this->issuedNote($invoice, BillingAdjustment::TYPE_DEBIT, 500);

        $this->actingAs($this->admin())
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.adjustments.apply', [$invoice, $note]))
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHas('success');

        $note->refresh();

        $this->assertSame(BillingAdjustment::STATUS_APPLIED, $note->status);
        $this->assertNotNull($note->linked_invoice_id);

        $linked = Invoice::findOrFail($note->linked_invoice_id);

        $this->assertSame($invoice->id, $linked->amendment_of_invoice_id);
        $this->assertSame($customer->id, $linked->customer_id);
    }

    public function test_a_user_without_invoices_edit_is_forbidden_on_create_and_store(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);

        $viewer = User::factory()->create();
        // The viewer role carries invoices.view, never invoices.edit.
        $viewer->assignRole('viewer');

        $this->actingAs($viewer)
            ->get(route('admin.invoices.adjustments.create', $invoice))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post(route('admin.invoices.adjustments.store', $invoice), [
                'type' => 'credit',
                'items' => [
                    ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100],
                ],
            ])
            ->assertForbidden();

        $this->assertSame(0, BillingAdjustment::query()->count());
    }

    public function test_a_note_belonging_to_another_invoice_returns_not_found_on_issue_and_apply(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);
        $otherInvoice = $this->invoice($customer, 1000);
        $note = $this->draftNote($otherInvoice);

        $this->actingAs($this->admin())
            ->post(route('admin.invoices.adjustments.issue', [$invoice, $note]))
            ->assertNotFound();

        $this->actingAs($this->admin())
            ->post(route('admin.invoices.adjustments.apply', [$invoice, $note]))
            ->assertNotFound();

        $note->refresh();

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->status);
        $this->assertNull($note->adjustment_no);
    }

    public function test_the_invoice_page_lists_the_notes_and_their_actions(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);
        $draft = $this->draftNote($invoice);
        $issuedCredit = $this->issuedNote($invoice, BillingAdjustment::TYPE_CREDIT, 200);
        $issuedDebit = $this->issuedNote($invoice, BillingAdjustment::TYPE_DEBIT, 150);

        $response = $this->actingAs($this->admin())->get(route('admin.invoices.show', $invoice));

        $response->assertOk();
        $response->assertSeeText('Adjustments');
        $response->assertSeeText('Draft');
        $response->assertSeeText('Credit');
        $response->assertSeeText('Debit');
        $response->assertSeeText($issuedCredit->adjustment_no);
        $response->assertSeeText($issuedDebit->adjustment_no);
        $response->assertSee(route('admin.invoices.adjustments.create', $invoice), false);
        $response->assertSee(route('admin.invoices.adjustments.issue', [$invoice, $draft]), false);
        $response->assertSee(route('admin.invoices.adjustments.apply', [$invoice, $issuedCredit]), false);
        $response->assertSee(route('admin.invoices.adjustments.apply', [$invoice, $issuedDebit]), false);
    }

    // ─────────────────────────────── helpers ───────────────────────────────

    private function admin(): User
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        foreach (['invoices.view', 'invoices.create', 'invoices.edit'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
            $adminRole->permissions()->syncWithoutDetaching($permission->id);
        }

        $user->assignRole('admin');

        return $user;
    }

    private function customer(): Customer
    {
        $user = User::factory()->create();

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Acme Hosting',
            'state_code' => '27',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(Customer $customer, float $total, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-ADJ-'.random_int(10000, 99999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ], $overrides));
    }

    private function draftNote(Invoice $invoice, string $type = BillingAdjustment::TYPE_CREDIT, float $amount = 300): BillingAdjustment
    {
        return app(BillingAdjustmentService::class)->create($invoice, $type, [
            'adjustment_date' => '2026-05-10',
        ], [
            ['description' => 'Service credit', 'quantity' => 1, 'unit_price' => $amount],
        ]);
    }

    private function issuedNote(Invoice $invoice, string $type, float $amount): BillingAdjustment
    {
        return app(BillingAdjustmentService::class)->issue($this->draftNote($invoice, $type, $amount));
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
}
