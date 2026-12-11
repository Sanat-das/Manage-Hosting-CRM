<?php

namespace Tests\Feature;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Credit/debit note documents (billing slice 6b-i).
 *
 * Covers the buyer snapshot, GST computation intra- and inter-state from the
 * invoice's place of supply, the derived line totals, financial-year document
 * numbering and every rejection path of create() and issue().
 */
class BillingAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private BillingAdjustmentService $adjustments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adjustments = app(BillingAdjustmentService::class);
    }

    public function test_a_credit_note_snapshots_the_invoice_customer_and_items(): void
    {
        $customer = $this->customer('27', [
            'first_name' => 'Asha',
            'last_name' => 'Rao',
            'address_line1' => '12 MG Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'postcode' => '411001',
            'country' => 'IN',
        ], '27ABCDE1234F1Z5');

        $invoice = $this->invoice($customer->id, 'sent', ['place_of_supply_code' => '27']);
        $invoiceItem = $invoice->items()->create([
            'description' => 'Hosting - October',
            'quantity' => 2,
            'unit_price' => 500.0,
            'total' => 1000.0,
        ]);

        $adjustment = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [
            'adjustment_date' => '2026-05-10',
            'reason' => 'Service downtime',
        ], [
            [
                'description' => 'Hosting - October',
                'quantity' => 2,
                'unit_price' => 500.0,
                'hsn_sac_code' => '998314',
                'invoice_item_id' => $invoiceItem->id,
            ],
        ], 42);

        $this->assertSame(BillingAdjustment::TYPE_CREDIT, $adjustment->type);
        $this->assertSame($invoice->id, $adjustment->invoice_id);
        $this->assertSame($customer->id, $adjustment->customer_id);
        $this->assertSame('Asha Rao', $adjustment->billing_name);
        $this->assertSame('12 MG Road, Pune, Maharashtra, 411001, IN', $adjustment->billing_address);
        $this->assertSame('27ABCDE1234F1Z5', $adjustment->customer_gstin);
        $this->assertSame('27', $adjustment->place_of_supply_code);
        $this->assertSame('2026-05-10', $adjustment->adjustment_date->toDateString());
        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $adjustment->status);
        $this->assertSame('Service downtime', $adjustment->reason);
        $this->assertNull($adjustment->adjustment_no);
        $this->assertNull($adjustment->issued_at);
        $this->assertSame(42, $adjustment->created_by);

        $this->assertCount(1, $adjustment->items);
        $item = $adjustment->items->first();

        $this->assertSame($invoiceItem->id, $item->invoice_item_id);
        $this->assertSame('Hosting - October', $item->description);
        $this->assertSame('998314', $item->hsn_sac_code);
        $this->assertSame(2, $item->quantity);
        $this->assertSame(500.0, (float) $item->unit_price);
        $this->assertSame(1000.0, (float) $item->total);
        $this->assertFalse($item->gst_enabled);

        $this->assertSame(1000.0, (float) $adjustment->subtotal);
        $this->assertSame(0.0, (float) $adjustment->tax);
        $this->assertSame(1000.0, (float) $adjustment->total);

        $this->assertDatabaseHas('billing_adjustments', [
            'id' => $adjustment->id,
            'type' => 'credit',
            'status' => 'draft',
        ]);
    }

    public function test_gst_is_computed_intra_state_from_the_invoice_place_of_supply(): void
    {
        $this->enableGst();

        $customer = $this->customer('27');
        $invoice = $this->invoice($customer->id, 'sent', ['place_of_supply_code' => '27']);

        $adjustment = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], [
            ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 1000.0],
        ]);

        // 18% intra-state: CGST 9% + SGST 9%, no IGST.
        $this->assertSame(9.0, (float) $adjustment->cgst_rate);
        $this->assertSame(90.0, (float) $adjustment->cgst_amount);
        $this->assertSame(9.0, (float) $adjustment->sgst_rate);
        $this->assertSame(90.0, (float) $adjustment->sgst_amount);
        $this->assertNull($adjustment->igst_rate);
        $this->assertSame(0.0, (float) $adjustment->igst_amount);
        $this->assertSame(180.0, (float) $adjustment->tax);

        $line = $adjustment->items->first();

        $this->assertTrue($line->gst_enabled);
        $this->assertSame('standard', $line->gst_type);
        $this->assertSame(18.0, (float) $line->gst_rate);
        $this->assertSame(9.0, (float) $line->cgst_rate);
        $this->assertSame(90.0, (float) $line->cgst_amount);
        $this->assertSame(9.0, (float) $line->sgst_rate);
        $this->assertSame(90.0, (float) $line->sgst_amount);
        $this->assertSame(0.0, (float) $line->igst_amount);
    }

    public function test_gst_is_computed_inter_state_from_the_invoice_place_of_supply(): void
    {
        $this->enableGst();

        // The customer is in Maharashtra (27); the invoice documents Karnataka
        // (29). The invoice's place of supply is authoritative, so this must
        // compute IGST, not the intra-state split.
        $customer = $this->customer('27');
        $invoice = $this->invoice($customer->id, 'sent', ['place_of_supply_code' => '29']);

        $adjustment = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], [
            ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 1000.0],
        ]);

        // 18% inter-state: IGST only.
        $this->assertSame(18.0, (float) $adjustment->igst_rate);
        $this->assertSame(180.0, (float) $adjustment->igst_amount);
        $this->assertNull($adjustment->cgst_rate);
        $this->assertSame(0.0, (float) $adjustment->cgst_amount);
        $this->assertNull($adjustment->sgst_rate);
        $this->assertSame(0.0, (float) $adjustment->sgst_amount);
        $this->assertSame(180.0, (float) $adjustment->tax);

        $line = $adjustment->items->first();

        $this->assertTrue($line->gst_enabled);
        $this->assertSame(18.0, (float) $line->igst_rate);
        $this->assertSame(180.0, (float) $line->igst_amount);
        $this->assertSame(0.0, (float) $line->cgst_amount);
        $this->assertSame(0.0, (float) $line->sgst_amount);
    }

    public function test_the_header_mirrors_the_computed_amounts_and_subtotal_plus_tax_equals_total(): void
    {
        $this->enableGst();

        $customer = $this->customer('27');
        $invoice = $this->invoice($customer->id, 'sent', ['place_of_supply_code' => '27']);

        $adjustment = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], [
            ['description' => 'Hosting', 'quantity' => 2, 'unit_price' => 300.0],
            ['description' => 'Domain', 'quantity' => 1, 'unit_price' => 400.0],
        ]);

        $this->assertSame(1000.0, (float) $adjustment->subtotal);
        $this->assertSame(180.0, (float) $adjustment->tax);
        $this->assertSame(1180.0, (float) $adjustment->total);
        $this->assertSame(
            round((float) $adjustment->subtotal + (float) $adjustment->tax, 2),
            (float) $adjustment->total,
        );

        $items = $adjustment->items;

        $this->assertEqualsWithDelta((float) $items->sum(fn ($item) => (float) $item->total), (float) $adjustment->subtotal, 0.001);
        $this->assertEqualsWithDelta((float) $items->sum(fn ($item) => (float) $item->cgst_amount), (float) $adjustment->cgst_amount, 0.001);
        $this->assertEqualsWithDelta((float) $items->sum(fn ($item) => (float) $item->sgst_amount), (float) $adjustment->sgst_amount, 0.001);
        $this->assertEqualsWithDelta(
            (float) $items->sum(fn ($item) => (float) $item->cgst_amount + (float) $item->sgst_amount + (float) $item->igst_amount),
            (float) $adjustment->tax,
            0.001,
        );
    }

    public function test_issuing_assigns_sequential_financial_year_credit_numbers(): void
    {
        $first = $this->draftNote('credit', adjustmentDate: '2026-05-10');
        $issued = $this->adjustments->issue($first);

        $this->assertSame('CN-2627-00001', $issued->adjustment_no);
        $this->assertSame(BillingAdjustment::STATUS_ISSUED, $issued->status);
        $this->assertNotNull($issued->issued_at);

        $second = $this->draftNote('credit', adjustmentDate: '2026-05-10');

        $this->assertSame('CN-2627-00002', $this->adjustments->issue($second)->adjustment_no);
    }

    public function test_a_debit_note_is_numbered_with_the_dn_prefix(): void
    {
        $note = $this->draftNote('debit', adjustmentDate: '2026-05-10');

        $this->assertSame('DN-2627-00001', $this->adjustments->issue($note)->adjustment_no);
    }

    public function test_a_note_cannot_be_issued_twice(): void
    {
        $issued = $this->adjustments->issue($this->draftNote());

        $this->assertValidationError('status', fn () => $this->adjustments->issue($issued));

        $fresh = $issued->fresh();

        $this->assertSame('CN-2627-00001', $fresh->adjustment_no);
        $this->assertSame(BillingAdjustment::STATUS_ISSUED, $fresh->status);
    }

    public function test_a_note_cannot_be_raised_on_a_terminal_invoice(): void
    {
        $customer = $this->customer();

        foreach (['void', 'cancelled', 'refunded'] as $status) {
            $invoice = $this->invoice($customer->id, $status);

            $this->assertValidationError('invoice', fn () => $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ]));
        }

        $this->assertDatabaseCount('billing_adjustments', 0);
    }

    public function test_a_note_requires_at_least_one_item(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id);

        $this->assertValidationError('items', fn () => $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], []));

        $this->assertDatabaseCount('billing_adjustments', 0);
    }

    public function test_the_item_total_is_derived_from_quantity_and_unit_price(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id);

        $adjustment = $this->adjustments->create($invoice, BillingAdjustment::TYPE_CREDIT, [], [
            // A stale posted total must not reach the document.
            ['description' => 'Hosting', 'quantity' => 3, 'unit_price' => 100.0, 'total' => 999999],
        ]);

        $this->assertSame(300.0, (float) $adjustment->items->first()->total);
        $this->assertSame(300.0, (float) $adjustment->subtotal);
        $this->assertSame(300.0, (float) $adjustment->total);
    }

    private function customer(string $stateCode = '27', array $userOverrides = [], ?string $taxId = null): Customer
    {
        $user = User::factory()->create($userOverrides);

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Acme Hosting',
            'tax_id' => $taxId,
            'state_code' => $stateCode,
            'status' => 'active',
        ]);
    }

    private function invoice(int $customerId, string $status = 'sent', array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-2026-'.random_int(10000, 99999),
            'amount' => 1000,
            'tax' => 0,
            'total' => 1000,
            'status' => $status,
            'due_date' => now()->addDays(7),
        ], $overrides));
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
     * @param  array<int, array<string, mixed>>  $items
     */
    private function draftNote(
        string $type = BillingAdjustment::TYPE_CREDIT,
        array $items = [['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 1000.0]],
        string $adjustmentDate = '2026-05-10',
    ): BillingAdjustment {
        $customer = $this->customer('27');
        $invoice = $this->invoice($customer->id, 'sent', ['place_of_supply_code' => '27']);

        return $this->adjustments->create($invoice, $type, ['adjustment_date' => $adjustmentDate], $items);
    }

    private function assertValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail("Expected a ValidationException for [{$key}].");
    }
}
