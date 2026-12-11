<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceVersionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The immutable financial history of an invoice: every money-moving mutation
 * appends a version with before/after snapshots, a field diff, the actor and
 * the monetary impacts, and no version is ever rewritten.
 */
final class InvoiceVersionHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_with_items_records_the_created_version(): void
    {
        $customer = $this->customer();

        $invoice = app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => 100.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.00, 'total' => 100.00],
        ]);

        $version = $this->latest($invoice);

        $this->assertSame(1, (int) $version->version);
        $this->assertSame(InvoiceVersionRecorder::TYPE_CREATED, $version->change_type);
        $this->assertSame('Invoice created', $version->reason);

        $snapshot = $version->snapshot;

        $this->assertSame($invoice->invoice_no, $snapshot['invoice']['invoice_no']);
        $this->assertSame($customer->id, (int) $snapshot['invoice']['customer_id']);
        $this->assertSame(100.0, (float) $snapshot['invoice']['amount']);

        $line = $invoice->items()->sole();

        $this->assertArrayHasKey($line->id, $snapshot['items']);
        $this->assertSame('Managed hosting', $snapshot['items'][$line->id]['description']);
        $this->assertSame(100.0, (float) $snapshot['items'][$line->id]['total']);
    }

    public function test_update_with_items_records_the_edit_and_keeps_the_old_version(): void
    {
        $invoice = $this->billedInvoice(100.00);

        $first = $this->latest($invoice);
        $firstAttributes = $first->getAttributes();

        $line = $invoice->items()->sole();

        app(BillingService::class)->updateWithItems($invoice, [
            'amount' => 200.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => $invoice->due_date->toDateString(),
        ], [
            ['id' => $line->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 200.00],
        ], null, 'Corrected the amount');

        $versions = InvoiceVersion::where('invoice_id', $invoice->id)->orderBy('version')->get();

        $this->assertCount(2, $versions);
        $this->assertSame(2, (int) $versions[1]->version);
        $this->assertSame(InvoiceVersionRecorder::TYPE_EDITED, $versions[1]->change_type);
        $this->assertSame('Corrected the amount', $versions[1]->reason);
        $this->assertArrayHasKey('invoice.total', $versions[1]->changed_fields);

        // Append-only: the earlier row is byte-identical to what was written.
        $this->assertSame($firstAttributes, $first->fresh()->getAttributes());
    }

    public function test_an_unrefreshed_invoice_does_not_record_phantom_default_field_changes(): void
    {
        $customer = $this->customer();

        $invoice = app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => 100.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.00, 'total' => 100.00],
        ]);

        $line = $invoice->items()->sole();

        // The very instance createWithItems() returned, never refreshed: it
        // does not carry the DB-defaulted discount / paid_amount columns.
        app(BillingService::class)->updateWithItems($invoice, [
            'amount' => 200.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => $invoice->due_date->toDateString(),
        ], [
            ['id' => $line->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 200.00],
        ], null, 'Corrected the amount');

        $changed = $this->latest($invoice)->changed_fields;

        // Untouched defaulted columns must not appear as null -> 0 changes…
        $this->assertArrayNotHasKey('invoice.discount', $changed);
        $this->assertArrayNotHasKey('invoice.paid_amount', $changed);

        // …while the real change is still recorded.
        $this->assertArrayHasKey('invoice.total', $changed);
    }

    public function test_a_legacy_invoice_gets_a_baseline_before_its_first_change(): void
    {
        $customer = $this->customer();
        $invoice = $this->directInvoice($customer, 100.00);

        $invoice->items()->create([
            'description' => 'Legacy line',
            'quantity' => 1,
            'unit_price' => 100.00,
            'total' => 100.00,
        ]);

        app(BillingService::class)->updateWithItems($invoice, [
            'amount' => 120.00,
            'status' => Invoice::STATUS_SENT,
            'due_date' => $invoice->due_date->toDateString(),
        ], [
            ['description' => 'Legacy line', 'quantity' => 1, 'unit_price' => 120.00],
        ]);

        $versions = InvoiceVersion::where('invoice_id', $invoice->id)->orderBy('version')->get();

        $this->assertCount(2, $versions);
        $this->assertSame(1, (int) $versions[0]->version);
        $this->assertSame(InvoiceVersionRecorder::TYPE_BASELINE, $versions[0]->change_type);
        $this->assertSame('Baseline captured before the first recorded change', $versions[0]->reason);
        $this->assertNull($versions[0]->changed_fields);
        $this->assertSame(100.0, (float) $versions[0]->snapshot['invoice']['total']);

        $this->assertSame(2, (int) $versions[1]->version);
        $this->assertSame(InvoiceVersionRecorder::TYPE_EDITED, $versions[1]->change_type);
    }

    public function test_record_payment_records_the_payment_impact(): void
    {
        $customer = $this->customer();
        $invoice = $this->directInvoice($customer, 1000.00);

        app(BillingService::class)->recordPayment($invoice->id, 400.00, 'bank_transfer');

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_PAYMENT_RECORDED, $version->change_type);
        $this->assertSame(400.0, (float) $version->payment_impact);
        $this->assertSame(0.0, (float) $version->accounting_impact);
    }

    public function test_an_overpayment_records_the_full_payment_impact_and_the_credit_created(): void
    {
        $customer = $this->customer();
        $invoice = $this->directInvoice($customer, 1000.00);

        $service = app(BillingService::class);
        $service->recordPayment($invoice->id, 400.00, 'bank_transfer');
        $service->recordPayment($invoice->id, 700.00, 'bank_transfer');

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_PAYMENT_RECORDED, $version->change_type);
        $this->assertSame(600.0, (float) $version->payment_impact);
        $this->assertSame(100.0, (float) $version->accounting_impact);
    }

    public function test_refund_records_the_amount_credited_back(): void
    {
        $customer = $this->customer();
        $invoice = $this->directInvoice($customer, 1000.00);

        $service = app(BillingService::class);
        $service->recordPayment($invoice->id, 1000.00, 'bank_transfer');

        $service->refund($invoice->fresh(), 'Customer cancelled');

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_REFUNDED, $version->change_type);
        $this->assertSame('Customer cancelled', $version->reason);
        $this->assertSame(0.0, (float) $version->payment_impact);
        $this->assertSame(1000.0, (float) $version->accounting_impact);
    }

    public function test_versions_are_append_only(): void
    {
        $invoice = $this->billedInvoice(100.00);

        $afterCreate = $this->rows($invoice);

        $line = $invoice->items()->sole();

        app(BillingService::class)->updateWithItems($invoice, [
            'amount' => 150.00,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => $invoice->due_date->toDateString(),
        ], [
            ['id' => $line->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 150.00],
        ]);

        $afterEdit = $this->rows($invoice);

        app(BillingService::class)->recordPayment($invoice->id, 50.00, 'bank_transfer');

        $afterPayment = $this->rows($invoice);

        $this->assertSame([1, 2, 3], array_map(fn (array $row): int => (int) $row['version'], $afterPayment));

        // Every earlier row is exactly as it was when written.
        $this->assertSame($afterCreate, array_slice($afterEdit, 0, 1));
        $this->assertSame($afterEdit, array_slice($afterPayment, 0, 2));
    }

    public function test_a_failed_mutation_leaves_no_version(): void
    {
        $customer = $this->customer(10.00);

        $invoice = app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => 100.00,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 100.00, 'total' => 100.00],
        ]);

        $countBefore = InvoiceVersion::where('invoice_id', $invoice->id)->count();

        try {
            app(BillingService::class)->recordPayment($invoice->id, 50.00, 'wallet');
            $this->fail('A wallet payment beyond the credit must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame($countBefore, InvoiceVersion::where('invoice_id', $invoice->id)->count());
    }

    private function latest(Invoice $invoice): InvoiceVersion
    {
        return InvoiceVersion::where('invoice_id', $invoice->id)->orderByDesc('version')->firstOrFail();
    }

    /**
     * Every version row of an invoice, raw attributes, in version order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(Invoice $invoice): array
    {
        return InvoiceVersion::where('invoice_id', $invoice->id)
            ->orderBy('version')
            ->get()
            ->map(fn (InvoiceVersion $version): array => $version->getAttributes())
            ->all();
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

    private function billedInvoice(float $amount = 100.00): Invoice
    {
        return app(BillingService::class)->createWithItems([
            'customer_id' => $this->customer()->id,
            'amount' => $amount,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount],
        ]);
    }

    private function directInvoice(Customer $customer, float $total): Invoice
    {
        return Invoice::create([
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-LEGACY-'.random_int(100000, 999999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ]);
    }
}
