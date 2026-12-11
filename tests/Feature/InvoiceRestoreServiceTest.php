<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceRestoreService;
use App\Services\Billing\InvoiceVersionRecorder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Restoring a previous invoice version: the document group (dates, buyer
 * details, paper trail) is always restorable, the amount group (lines,
 * discount, place of supply) goes back through the settlement engine, and
 * every restore is recorded as a restored version pointing at its source.
 * Payment rows are never rewritten.
 */
final class InvoiceRestoreServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_document_restore_brings_back_the_earlier_document_and_records_a_restored_version(): void
    {
        $invoice = $this->billedInvoice(100.00, [
            'billing_address' => '1 Original Street',
            'reference' => 'REF-ORIGINAL',
        ]);

        $created = $this->version($invoice, 1);

        $this->editInvoice($invoice, [
            'billing_address' => '2 Changed Street',
            'reference' => 'REF-CHANGED',
        ]);

        $restored = app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, false, 'Bring back the original document');

        $this->assertSame('1 Original Street', $restored->billing_address);
        $this->assertSame('REF-ORIGINAL', $restored->reference);

        $version = $this->latestVersion($restored);

        $this->assertSame(InvoiceVersionRecorder::TYPE_RESTORED, $version->change_type);
        $this->assertSame((int) $created->id, (int) $version->restored_from_version_id);
        $this->assertSame('Bring back the original document', $version->reason);
        $this->assertSame(3, (int) $version->version);
    }

    public function test_an_amount_restore_brings_back_the_lines_and_the_discount(): void
    {
        $invoice = $this->billedInvoice(100.00);
        $created = $this->version($invoice, 1);

        $this->editInvoice($invoice, ['discount' => 20.00], [
            ['description' => 'Managed hosting', 'quantity' => 2, 'unit_price' => 250.00],
        ]);

        $restored = app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, true, 'Bring back the original lines');

        $this->assertSame(100.0, (float) $restored->total);
        $this->assertSame(0.0, (float) $restored->discount);
        $this->assertSame(100.0, (float) $restored->items()->sole()->total);

        $version = $this->latestVersion($restored);

        $this->assertSame(InvoiceVersionRecorder::TYPE_RESTORED, $version->change_type);
        $this->assertSame((int) $created->id, (int) $version->restored_from_version_id);
    }

    public function test_an_amount_restore_brings_back_the_snapshotted_tax_rate_override(): void
    {
        $invoice = $this->billedInvoice(1000.00, [], ['tax_rate_override' => 5]);
        $created = $this->version($invoice, 1);

        $line = $invoice->items()->sole();

        $this->editInvoice($invoice, [], [
            ['id' => (int) $line->id, 'description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 1000.00, 'tax_rate_override' => 12],
        ]);

        $this->assertSame(12.0, (float) $invoice->fresh()->items()->sole()->tax_rate_override);

        app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, true, 'Bring back the original rate');

        $this->assertSame(5.0, (float) $invoice->fresh()->items()->sole()->tax_rate_override);
    }

    public function test_an_amount_restore_on_a_paid_invoice_keeps_the_payment_rows(): void
    {
        $invoice = $this->billedInvoice(1000.00);
        $created = $this->version($invoice, 1);

        app(BillingService::class)->recordPayment($invoice->id, 600.00, 'bank_transfer');

        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $paymentAttributes = $payment->getAttributes();

        $this->editInvoice($invoice->fresh(), [], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 500.00],
        ]);

        $restored = app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, true, 'Restore the original amount');

        $this->assertSame($paymentAttributes, $payment->fresh()->getAttributes());
        $this->assertLessThanOrEqual((float) $restored->total, (float) $restored->paid_amount);
        $this->assertSame(InvoiceVersionRecorder::TYPE_RESTORED, $this->latestVersion($restored)->change_type);
    }

    public function test_a_cross_financial_year_invoice_date_target_is_rejected_and_changes_nothing(): void
    {
        $invoice = $this->billedInvoice(100.00, ['invoice_date' => '2026-03-31']);
        $created = $this->version($invoice, 1);

        $this->editInvoice($invoice, ['invoice_date' => '2026-05-10']);

        $before = $invoice->fresh()->getAttributes();
        $versionCount = InvoiceVersion::where('invoice_id', $invoice->id)->count();

        try {
            app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, false, 'Move the date back');
            $this->fail('A cross-financial-year invoice date must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'The invoice date cannot move outside the financial year of the invoice number.',
                $exception->errors()['invoice_date'][0]
            );
        }

        $this->assertSame($before['invoice_date'], $invoice->fresh()->getAttributes()['invoice_date']);
        $this->assertSame($versionCount, InvoiceVersion::where('invoice_id', $invoice->id)->count());
    }

    public function test_a_terminal_invoice_blocks_amount_restores_but_still_restores_documents(): void
    {
        $invoice = $this->billedInvoice(100.00, ['reference' => 'REF-ORIGINAL']);
        $created = $this->version($invoice, 1);

        $this->editInvoice($invoice, ['reference' => 'REF-CHANGED'], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 150.00],
        ]);

        $invoice->fresh()->update(['status' => Invoice::STATUS_VOID]);

        $preview = app(InvoiceRestoreService::class)->preview($invoice->fresh(), $created);

        $this->assertSame(
            'Amounts cannot be restored on a void, cancelled or refunded invoice.',
            $preview['blockers']['amounts']
        );

        try {
            app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, true, 'Bring everything back');
            $this->fail('Amounts on a terminal invoice must be blocked.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Amounts cannot be restored on a void, cancelled or refunded invoice.',
                $exception->errors()['restore'][0]
            );
        }

        $restored = app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, false, 'Bring back the document');

        $this->assertSame('REF-ORIGINAL', $restored->reference);
        $this->assertSame(Invoice::STATUS_VOID, $restored->status);
        $this->assertSame(150.0, (float) $restored->total);
    }

    public function test_restoring_the_latest_version_is_rejected(): void
    {
        $invoice = $this->billedInvoice(100.00);
        $latest = $this->latestVersion($invoice);

        $preview = app(InvoiceRestoreService::class)->preview($invoice->fresh(), $latest);

        $this->assertSame('This is already the current version.', $preview['blockers']['version']);

        try {
            app(InvoiceRestoreService::class)->restore($invoice->fresh(), $latest, false, 'No-op restore');
            $this->fail('The latest version must not be restorable.');
        } catch (ValidationException $exception) {
            $this->assertSame('This is already the current version.', $exception->errors()['restore'][0]);
        }
    }

    public function test_a_missing_reason_is_rejected(): void
    {
        $invoice = $this->billedInvoice(100.00);
        $created = $this->version($invoice, 1);

        $this->editInvoice($invoice, ['reference' => 'REF-CHANGED']);

        try {
            app(InvoiceRestoreService::class)->restore($invoice->fresh(), $created, false, '   ');
            $this->fail('A restore without a reason must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame('A reason is required to restore a version.', $exception->errors()['reason'][0]);
        }
    }

    public function test_a_version_of_another_invoice_is_rejected(): void
    {
        $invoice = $this->billedInvoice(100.00);
        $other = $this->billedInvoice(200.00);

        $this->expectException(ModelNotFoundException::class);

        app(InvoiceRestoreService::class)->preview($invoice, $this->version($other, 1));
    }

    public function test_preview_reports_the_document_diff_and_the_item_change_flag(): void
    {
        $invoice = $this->billedInvoice(100.00, ['reference' => 'REF-ORIGINAL']);
        $created = $this->version($invoice, 1);

        $this->editInvoice($invoice, ['reference' => 'REF-CHANGED'], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 150.00],
        ]);

        $preview = app(InvoiceRestoreService::class)->preview($invoice->fresh(), $created);

        $this->assertSame(['before' => 'REF-CHANGED', 'after' => 'REF-ORIGINAL'], $preview['document']['reference']);
        $this->assertTrue($preview['items']['changed']);
        $this->assertSame(150.0, $preview['items']['current'][0]['unit_price']);
        $this->assertSame(100.0, $preview['items']['target'][0]['total']);
        $this->assertSame([], $preview['blockers']);
        $this->assertFalse($preview['has_payments']);
        $this->assertSame(1, $preview['target_version']);
        $this->assertSame(InvoiceVersionRecorder::TYPE_CREATED, $preview['target_change_type']);
        $this->assertNotNull($preview['target_created_at']);
    }

    private function version(Invoice $invoice, int $number): InvoiceVersion
    {
        return InvoiceVersion::where('invoice_id', $invoice->id)
            ->where('version', $number)
            ->firstOrFail();
    }

    private function latestVersion(Invoice $invoice): InvoiceVersion
    {
        return InvoiceVersion::where('invoice_id', $invoice->id)
            ->orderByDesc('version')
            ->firstOrFail();
    }

    /**
     * An invoice raised through the billing engine, so its lines and versions
     * exist the way the application writes them.
     *
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $itemOverrides
     */
    private function billedInvoice(float $amount = 100.00, array $overrides = [], array $itemOverrides = []): Invoice
    {
        return app(BillingService::class)->createWithItems(array_merge([
            'customer_id' => $this->customer()->id,
            'amount' => $amount,
            'status' => Invoice::STATUS_DRAFT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], $overrides), [
            array_merge(['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount], $itemOverrides),
        ]);
    }

    /**
     * Edit an invoice through the engine, so the edit is a real version.
     *
     * @param  array<string, mixed>  $overrides
     * @param  array<int, array<string, mixed>>|null  $items
     */
    private function editInvoice(Invoice $invoice, array $overrides = [], ?array $items = null): void
    {
        $current = $invoice->fresh();

        $items ??= $current->items()->orderBy('id')->get()->map(static fn ($line): array => [
            'id' => (int) $line->id,
            'description' => (string) $line->description,
            'quantity' => (int) $line->quantity,
            'unit_price' => (float) $line->unit_price,
        ])->all();

        $amount = round(array_sum(array_map(
            static fn (array $item): float => (float) $item['quantity'] * (float) $item['unit_price'],
            $items
        )), 2);

        app(BillingService::class)->updateWithItems($current, array_merge([
            'amount' => $amount,
            'status' => $current->status,
            'due_date' => $current->due_date?->toDateString(),
        ], $overrides), $items);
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
