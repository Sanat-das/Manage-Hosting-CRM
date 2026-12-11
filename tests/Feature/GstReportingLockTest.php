<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GST reporting locks: once an IRN is generated or the invoice is carried in
 * GSTR-1, the document fields feeding that statutory record are frozen. The
 * IRN/GSTR-1 state itself is maintained through its own actions, and
 * cancelling the IRN unlocks the invoice again.
 */
final class GstReportingLockTest extends TestCase
{
    use RefreshDatabase;

    private const GST_LOCK_MESSAGE = 'This invoice has an IRN or is reported in GSTR-1, so its identity and tax fields cannot be edited directly. Cancel the IRN within its window, amend the return, or void and reissue the invoice.';

    private function actingAsEditor(): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        foreach (['invoices.view', 'invoices.create', 'invoices.edit'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
            $adminRole->permissions()->syncWithoutDetaching($permission->id);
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(array $overrides = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'customer_id' => $this->customer()->id,
            'invoice_no' => 'INV-2627-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'amount' => 100.0,
            'tax' => 0,
            'total' => 100.0,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
            'invoice_date' => now()->toDateString(),
        ], $overrides));

        $invoice->items()->create([
            'description' => 'Hosting',
            'quantity' => 1,
            'unit_price' => 100.0,
            'total' => 100.0,
        ]);

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function irnInvoice(array $overrides = []): Invoice
    {
        return $this->invoice(array_merge([
            'irn' => str_repeat('a', 64),
            'irn_status' => 'generated',
            'ack_no' => '112233445566778',
            'ack_date' => now(),
            'irn_generated_at' => now(),
        ], $overrides));
    }

    public function test_items_posted_on_an_irn_invoice_are_rejected_but_notes_still_save(): void
    {
        $invoice = $this->irnInvoice();
        $line = $invoice->items()->sole();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'status' => $invoice->status,
                'items' => [
                    ['id' => $line->id, 'description' => 'Rewritten line', 'quantity' => 2, 'unit_price' => 500.0],
                ],
            ])
            ->assertSessionHasErrors(['gst' => self::GST_LOCK_MESSAGE]);

        $invoice->refresh();
        $this->assertSame('Hosting', $invoice->items()->sole()->description);
        $this->assertSame(100.0, (float) $invoice->total);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'status' => $invoice->status,
                'notes' => 'Internal note only',
            ])
            ->assertRedirect();

        $this->assertSame('Internal note only', $invoice->fresh()->notes);
    }

    public function test_customer_gstin_posted_on_an_irn_invoice_is_rejected(): void
    {
        $invoice = $this->irnInvoice(['customer_gstin' => '27AAAAA0000A1Z5']);

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'status' => $invoice->status,
                'customer_gstin' => '29BBBBB0000B1Z5',
            ])
            ->assertSessionHasErrors(['gst' => self::GST_LOCK_MESSAGE]);

        $this->assertSame('27AAAAA0000A1Z5', $invoice->fresh()->customer_gstin);
    }

    public function test_items_posted_on_a_gstr1_reported_invoice_are_rejected(): void
    {
        $invoice = $this->invoice([
            'gstr1_period' => '2026-12',
            'gstr1_status' => 'reported',
            'gstr1_reported_at' => now(),
        ]);
        $line = $invoice->items()->sole();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'status' => $invoice->status,
                'items' => [
                    ['id' => $line->id, 'description' => 'Rewritten line', 'quantity' => 1, 'unit_price' => 50.0],
                ],
            ])
            ->assertSessionHasErrors(['gst' => self::GST_LOCK_MESSAGE]);

        $invoice->refresh();
        $this->assertSame('Hosting', $invoice->items()->sole()->description);
        $this->assertSame(100.0, (float) $invoice->total);
    }

    public function test_an_invoice_whose_irn_was_cancelled_can_be_edited_again(): void
    {
        $invoice = $this->invoice([
            'irn' => str_repeat('b', 64),
            'irn_status' => 'cancelled',
            'irn_generated_at' => now()->subDay(),
            'irn_cancelled_at' => now(),
            'irn_cancel_reason' => 'Wrong details',
        ]);
        $line = $invoice->items()->sole();

        $this->actingAsEditor()
            ->put(route('admin.invoices.update', $invoice), [
                'status' => $invoice->status,
                'items' => [
                    ['id' => $line->id, 'description' => 'Corrected line', 'quantity' => 2, 'unit_price' => 50.0],
                ],
            ])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame('Corrected line', $invoice->items()->sole()->description);
        $this->assertSame(100.0, (float) $invoice->total);
    }

    public function test_recording_an_irn_through_the_route_stores_the_fields_and_marks_it_generated(): void
    {
        $invoice = $this->invoice();
        $irn = str_repeat('c', 64);

        $this->actingAsEditor()
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.e-invoice', $invoice), [
                'irn' => $irn,
                'ack_no' => '112233445566778',
                'ack_date' => '2026-12-10 10:00:00',
                'qr_code' => 'QR-PAYLOAD',
            ])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $invoice->refresh();

        $this->assertSame($irn, $invoice->irn);
        $this->assertSame('generated', $invoice->irn_status);
        $this->assertSame('112233445566778', $invoice->ack_no);
        $this->assertNotNull($invoice->ack_date);
        $this->assertSame('QR-PAYLOAD', $invoice->qr_code);
        $this->assertNotNull($invoice->irn_generated_at);
        $this->assertTrue($invoice->hasGeneratedIrn());

        $this->actingAsEditor()
            ->get(route('admin.invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Statutory reporting')
            ->assertSee($irn);

        $this->assertDatabaseHas('activity_log', [
            'action' => 'invoice.e_invoice_recorded',
            'subject_id' => $invoice->id,
        ]);
    }

    public function test_recording_an_irn_twice_is_refused(): void
    {
        $invoice = $this->irnInvoice();
        $original = $invoice->irn;

        $this->actingAsEditor()
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.e-invoice', $invoice), ['irn' => str_repeat('d', 64)])
            ->assertSessionHasErrors('irn');

        $invoice->refresh();
        $this->assertSame($original, $invoice->irn);
        $this->assertSame('generated', $invoice->irn_status);
    }

    public function test_cancelling_an_irn_within_24_hours_stores_the_reason_and_marks_it_cancelled(): void
    {
        $invoice = $this->irnInvoice(['irn_generated_at' => now()->subHours(2)]);

        $this->actingAsEditor()
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.e-invoice.cancel', $invoice), ['reason' => 'Wrong buyer GSTIN'])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $invoice->refresh();

        $this->assertSame('cancelled', $invoice->irn_status);
        $this->assertSame('Wrong buyer GSTIN', $invoice->irn_cancel_reason);
        $this->assertNotNull($invoice->irn_cancelled_at);
        $this->assertFalse($invoice->hasGeneratedIrn());
        $this->assertFalse($invoice->isGstLocked());

        $this->assertDatabaseHas('activity_log', [
            'action' => 'invoice.e_invoice_cancelled',
            'subject_id' => $invoice->id,
        ]);
    }

    public function test_cancelling_an_irn_after_24_hours_is_refused(): void
    {
        $invoice = $this->irnInvoice(['irn_generated_at' => now()->subHours(25)]);

        $this->actingAsEditor()
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.e-invoice.cancel', $invoice), ['reason' => 'Too late'])
            ->assertSessionHasErrors(['reason' => 'The IRN cancellation window has closed. Raise a credit note or void and reissue the invoice instead.']);

        $invoice->refresh();
        $this->assertSame('generated', $invoice->irn_status);
        $this->assertNull($invoice->irn_cancel_reason);
        $this->assertNull($invoice->irn_cancelled_at);
    }

    public function test_recording_a_gstr1_period_and_status_persists(): void
    {
        $invoice = $this->invoice();

        $this->actingAsEditor()
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.gstr1', $invoice), ['period' => '2026-12', 'status' => 'reported'])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $invoice->refresh();

        $this->assertSame('2026-12', $invoice->gstr1_period);
        $this->assertSame('reported', $invoice->gstr1_status);
        $this->assertNotNull($invoice->gstr1_reported_at);
        $this->assertTrue($invoice->isGstReported());
        $this->assertTrue($invoice->isGstLocked());

        $this->assertDatabaseHas('activity_log', [
            'action' => 'invoice.gstr1_recorded',
            'subject_id' => $invoice->id,
        ]);
    }

    public function test_the_edit_page_of_an_irn_invoice_hides_the_locked_fields_and_explains_the_lock(): void
    {
        $invoice = $this->irnInvoice([
            'billing_name' => 'Asha Rao',
            'billing_email' => 'asha@example.com',
            'billing_address' => '1 MG Road',
            'shipping_address' => '2 MG Road',
            'customer_gstin' => '27AAAAA0000A1Z5',
        ]);

        $response = $this->actingAsEditor()->get(route('admin.invoices.edit', $invoice));

        $response->assertOk();
        $response->assertSee('locked by statutory reporting');

        foreach (['invoice_date', 'billing_name', 'billing_email', 'billing_address', 'shipping_address', 'customer_gstin'] as $field) {
            $response->assertDontSee('name="'.$field.'"', false);
        }

        // The non-statutory paper trail stays editable.
        foreach (['status', 'due_date', 'payment_terms', 'reference', 'remarks', 'notes'] as $field) {
            $response->assertSee('name="'.$field.'"', false);
        }
    }
}
