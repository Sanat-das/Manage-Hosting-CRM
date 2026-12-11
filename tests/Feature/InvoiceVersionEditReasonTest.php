<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\InvoiceVersionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every admin invoice edit carries a reason onto the immutable version
 * history, and the paths that bypass BillingService (the amount-locked
 * header edit and the send action) record their own versions.
 */
final class InvoiceVersionEditReasonTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unlocked_edit_stores_the_reason_on_the_edited_version(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT);

        $this->actingAsAdmin()->put(route('admin.invoices.update', $invoice), [
            'status' => 'sent',
            'due_date' => $invoice->due_date->toDateString(),
            'edit_reason' => 'Corrected the line description',
            'items' => [
                ['id' => $invoice->items()->sole()->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertRedirect(route('admin.invoices.show', $invoice));

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_EDITED, $version->change_type);
        $this->assertSame('Corrected the line description', $version->reason);
    }

    public function test_a_locked_edit_stores_the_reason_without_moving_money(): void
    {
        $customer = $this->customer();
        $paidAt = now()->subDay()->startOfSecond();

        $invoice = $this->invoice($customer->id, Invoice::STATUS_PAID, [
            'paid_amount' => 100.0,
            'paid_at' => $paidAt,
        ]);

        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 100.0,
            'method' => 'cash',
            'status' => 'completed',
        ]);

        $this->actingAsAdmin()->put(route('admin.invoices.update', $invoice), [
            'status' => 'paid',
            'billing_name' => 'Asha Rao',
            'edit_reason' => 'Buyer name corrected',
        ])->assertRedirect(route('admin.invoices.show', $invoice));

        $invoice->refresh();

        $this->assertSame('Asha Rao', $invoice->billing_name);
        $this->assertSame(100.0, (float) $invoice->total);
        $this->assertSame(100.0, (float) $invoice->paid_amount);
        $this->assertSame($paidAt->toDateTimeString(), $invoice->paid_at->toDateTimeString());
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_EDITED, $version->change_type);
        $this->assertSame('Buyer name corrected', $version->reason);
        $this->assertSame('Asha Rao', $version->snapshot['invoice']['billing_name']);
    }

    public function test_a_locked_status_change_records_a_status_changed_version(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_PARTIAL, [
            'paid_amount' => 40.0,
        ]);

        $this->actingAsAdmin()->put(route('admin.invoices.update', $invoice), [
            'status' => 'overdue',
            'edit_reason' => 'Payment window lapsed',
        ])->assertRedirect(route('admin.invoices.show', $invoice));

        $this->assertSame(Invoice::STATUS_OVERDUE, $invoice->fresh()->status);

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_STATUS_CHANGED, $version->change_type);
        $this->assertSame('Payment window lapsed', $version->reason);
        $this->assertSame('overdue', $version->snapshot['invoice']['status']);
        $this->assertSame('partial', $version->changed_fields['invoice.status']['before']);
    }

    public function test_sending_a_draft_records_the_sent_status_version(): void
    {
        $this->makeTemplate('invoice_created', 'Invoice {{invoice_no}}', 'Invoice {{invoice_no}} body');

        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_DRAFT);

        $this->actingAsAdmin()
            ->post(route('admin.invoices.send', $invoice))
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $this->assertSame(Invoice::STATUS_SENT, $invoice->fresh()->status);

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_STATUS_CHANGED, $version->change_type);
        $this->assertSame('Invoice sent', $version->reason);
        $this->assertSame('sent', $version->snapshot['invoice']['status']);
    }

    public function test_resending_a_non_draft_invoice_adds_no_version(): void
    {
        $this->makeTemplate('invoice_created', 'Invoice {{invoice_no}}', 'Invoice {{invoice_no}} body');

        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT);

        $this->actingAsAdmin()
            ->post(route('admin.invoices.send', $invoice))
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $this->assertSame(1, \DB::table('emails')->count());
        $this->assertSame(Invoice::STATUS_SENT, $invoice->fresh()->status);
        $this->assertSame(0, InvoiceVersion::where('invoice_id', $invoice->id)->count());
    }

    private function latest(Invoice $invoice): InvoiceVersion
    {
        return InvoiceVersion::where('invoice_id', $invoice->id)->orderByDesc('version')->firstOrFail();
    }

    private function makeTemplate(string $name, string $subject, string $body): EmailTemplate
    {
        return EmailTemplate::create([
            'name' => $name,
            'subject' => $subject,
            'body' => $body,
            'status' => 'active',
        ]);
    }

    private function actingAsAdmin()
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        foreach (['invoices.view', 'invoices.create', 'invoices.edit'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst(str_replace('.', ' ', $name))]);
            $adminRole->permissions()->syncWithoutDetaching([$permission->id]);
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

    private function invoice(int $customerId, string $status, array $overrides = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-2026-'.random_int(10000, 99999),
            'amount' => 100.0,
            'tax' => 0,
            'total' => 100.0,
            'status' => $status,
            'due_date' => now()->addDays(7),
        ], $overrides));

        $invoice->items()->create([
            'description' => 'Hosting',
            'quantity' => 1,
            'unit_price' => 100.0,
            'total' => 100.0,
        ]);

        return $invoice;
    }
}
