<?php

namespace Tests\Feature;

use App\Contracts\EInvoiceDriver;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Billing\ManualEInvoiceDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * GST reporting state: the IRN recorded for an invoice and its place in the
 * GSTR-1 return decide whether the document fields are still editable.
 */
class GstReportingStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_invoice_defaults_to_no_irn_and_unreported(): void
    {
        $invoice = $this->invoice()->fresh();

        $this->assertSame('not_applicable', $invoice->irn_status);
        $this->assertSame('not_reported', $invoice->gstr1_status);
        $this->assertFalse($invoice->hasIrn());
        $this->assertFalse($invoice->hasGeneratedIrn());
        $this->assertFalse($invoice->isGstReported());
        $this->assertFalse($invoice->isGstLocked());
        $this->assertSame([], $invoice->gstLockedFields());
    }

    public function test_generated_irn_locks_the_gst_document_fields(): void
    {
        $invoice = $this->invoice([
            'irn' => str_repeat('a', 64),
            'irn_status' => 'generated',
            'ack_no' => '112233445566778',
            'ack_date' => now(),
            'irn_generated_at' => now(),
        ])->fresh();

        $this->assertTrue($invoice->hasIrn());
        $this->assertTrue($invoice->hasGeneratedIrn());
        $this->assertTrue($invoice->isGstLocked());

        $locked = $invoice->gstLockedFields();

        foreach (['items', 'customer_gstin', 'place_of_supply_code', 'total'] as $field) {
            $this->assertContains($field, $locked);
        }
    }

    public function test_reported_gstr1_locks_even_without_an_irn(): void
    {
        $reported = $this->invoice([
            'gstr1_status' => 'reported',
            'gstr1_period' => '2026-12',
            'gstr1_reported_at' => now(),
        ])->fresh();

        $this->assertTrue($reported->isGstReported());
        $this->assertTrue($reported->isGstLocked());
        $this->assertContains('invoice_no', $reported->gstLockedFields());

        $filed = $this->invoice([
            'gstr1_status' => 'filed',
            'gstr1_period' => '2026-12',
        ])->fresh();

        $this->assertTrue($filed->isGstReported());
        $this->assertTrue($filed->isGstLocked());
    }

    public function test_cancelled_irn_is_kept_but_does_not_lock(): void
    {
        $irn = str_repeat('b', 64);

        $invoice = $this->invoice([
            'irn' => $irn,
            'irn_status' => 'cancelled',
            'irn_cancelled_at' => now(),
            'irn_cancel_reason' => 'Duplicate IRN',
        ])->fresh();

        $this->assertTrue($invoice->hasIrn());
        $this->assertFalse($invoice->hasGeneratedIrn());
        $this->assertFalse($invoice->isGstLocked());
        $this->assertSame([], $invoice->gstLockedFields());
        $this->assertSame($irn, $invoice->irn);
        $this->assertSame('Duplicate IRN', $invoice->irn_cancel_reason);
        $this->assertNotNull($invoice->irn_cancelled_at);
    }

    public function test_manual_driver_normalizes_the_payload_without_persisting(): void
    {
        $driver = new ManualEInvoiceDriver;
        $this->assertSame('manual', $driver->name());

        $invoice = $this->invoice()->fresh();

        $result = $driver->generate($invoice, [
            'irn' => '  '.str_repeat('c', 64).'  ',
            'ack_no' => ' 112233445566778 ',
            'ack_date' => ' 2026-12-10 10:00:00 ',
            'qr_code' => '   ',
        ]);

        $this->assertSame(str_repeat('c', 64), $result['irn']);
        $this->assertSame('112233445566778', $result['ack_no']);
        $this->assertSame('2026-12-10 10:00:00', $result['ack_date']);
        $this->assertNull($result['qr_code']);

        $minimal = $driver->generate($invoice, ['irn' => str_repeat('d', 64)]);
        $this->assertSame([
            'irn' => str_repeat('d', 64),
            'ack_no' => null,
            'ack_date' => null,
            'qr_code' => null,
        ], $minimal);

        $invoice->refresh();
        $this->assertNull($invoice->irn);
        $this->assertSame('not_applicable', $invoice->irn_status);

        try {
            $driver->generate($invoice, ['irn' => '   ']);
            $this->fail('Expected an InvalidArgumentException for an empty IRN.');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertSame(['status' => 'cancelled'], $driver->cancel($invoice, 'Duplicate'));

        $invoice->refresh();
        $this->assertNull($invoice->irn_cancelled_at);
        $this->assertNull($invoice->irn_cancel_reason);
    }

    public function test_container_resolves_the_manual_einvoice_driver(): void
    {
        $driver = app(EInvoiceDriver::class);

        $this->assertInstanceOf(ManualEInvoiceDriver::class, $driver);
        $this->assertSame('manual', $driver->name());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(array $overrides = []): Invoice
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        $customer = Customer::create([
            'user_id' => $user->id,
            'state_code' => '27',
            'status' => 'active',
        ]);

        return Invoice::create(array_merge([
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-2627-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'amount' => 100.0,
            'tax' => 0,
            'total' => 100.0,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ], $overrides));
    }
}
