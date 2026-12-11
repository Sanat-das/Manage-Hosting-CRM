<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\Order;
use App\Models\Product;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\InvoiceVersionRecorder;
use App\Services\Billing\UpgradeRequestService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Invoice status writes that bypass BillingService still append to the
 * immutable version history: upgrade cancellation, order ending, the
 * storefront draft → sent flip, and the overdue sweep. The history is the legal
 * record, so each of those paths must leave a status_changed row with the
 * before state in changed_fields.
 */
final class InvoiceVersionStatusPathsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_an_upgrade_voids_the_invoice_and_records_a_status_version(): void
    {
        $customer = $this->customer();
        $from = $this->product('Basic Hosting', 100.00);
        $to = $this->product('Pro Hosting', 200.00);
        $order = $this->order($customer, $from);

        $invoice = app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'amount' => 50.00,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ], [
            ['description' => 'Upgrade to Pro Hosting', 'quantity' => 1, 'unit_price' => 50.00, 'total' => 50.00],
        ]);

        $request = UpgradeRequest::create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'from_product_id' => $from->id,
            'to_product_id' => $to->id,
            'upgrade_type' => 'product',
            'status' => UpgradeRequest::STATUS_PENDING,
            'billing_cycle' => 'monthly',
            'payable' => 50.00,
        ]);

        app(UpgradeRequestService::class)->cancel($request, 'Customer asked');

        $this->assertSame(Invoice::STATUS_VOID, $invoice->fresh()->status);

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_STATUS_CHANGED, $version->change_type);
        $this->assertSame('Upgrade invoice cancelled', $version->reason);
        $this->assertSame(Invoice::STATUS_SENT, $version->changed_fields['invoice.status']['before']);
        $this->assertSame(Invoice::STATUS_VOID, $version->changed_fields['invoice.status']['after']);
    }

    public function test_ending_an_order_voids_the_invoice_and_records_a_status_version(): void
    {
        $customer = $this->customer();
        $product = $this->product('Shared Hosting', 100.00);
        $order = $this->order($customer, $product);

        $invoice = Invoice::create([
            'invoice_no' => 'INV-2026-'.random_int(10000, 99999),
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'amount' => 100.00,
            'tax' => 0,
            'total' => 100.00,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7)->toDateString(),
        ]);

        app(OrderService::class)->cancel($order, 'Customer changed their mind');

        $this->assertSame(Invoice::STATUS_VOID, $invoice->fresh()->status);

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_STATUS_CHANGED, $version->change_type);
        $this->assertSame("Order {$order->order_number} cancelled: invoice voided", $version->reason);
        $this->assertSame(Invoice::STATUS_SENT, $version->changed_fields['invoice.status']['before']);
        $this->assertSame(Invoice::STATUS_VOID, $version->changed_fields['invoice.status']['after']);
    }

    public function test_the_overdue_sweep_records_a_status_version_with_the_before_status(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_SENT, daysOverdue: 5);

        $this->artisan('invoices:overdue-check')->assertExitCode(0);

        $this->assertSame(Invoice::STATUS_OVERDUE, $invoice->fresh()->status);

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_STATUS_CHANGED, $version->change_type);
        $this->assertSame('Marked overdue', $version->reason);
        $this->assertSame(Invoice::STATUS_SENT, $version->changed_fields['invoice.status']['before']);
        $this->assertSame(Invoice::STATUS_OVERDUE, $version->changed_fields['invoice.status']['after']);
    }

    public function test_the_overdue_sweep_writes_no_version_when_the_status_does_not_change(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_SENT, daysOverdue: 5);

        $this->artisan('invoices:overdue-check')->assertExitCode(0);

        $countAfterFirstRun = InvoiceVersion::where('invoice_id', $invoice->id)->count();

        // Second run: nothing is past due in an unpaid state any more, so the
        // mass update touches no row and no version may be appended.
        $this->artisan('invoices:overdue-check')->assertExitCode(0);

        $this->assertSame($countAfterFirstRun, InvoiceVersion::where('invoice_id', $invoice->id)->count());
        $this->assertSame(1, InvoiceVersion::where('invoice_id', $invoice->id)
            ->where('change_type', InvoiceVersionRecorder::TYPE_STATUS_CHANGED)
            ->count());
    }

    public function test_the_storefront_send_records_a_status_version(): void
    {
        Queue::fake();

        EmailTemplate::create([
            'name' => 'invoice_created',
            'subject' => 'Invoice {{invoice_no}}',
            'body' => 'Pay at {{pay_url}}',
            'status' => 'active',
        ]);

        $customer = $this->customer();

        $product = $this->product('Storefront Hosting', 100.00);

        $this->withSession(['cart' => [[
            'product_id' => $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'domain' => 'example.test',
        ]]]);

        $this->actingAs($customer->user)
            ->post(route('client.store.checkout.post'))
            ->assertRedirect();

        $invoice = Invoice::sole();

        $this->assertSame(Invoice::STATUS_SENT, $invoice->status);

        $version = $this->latest($invoice);

        $this->assertSame(InvoiceVersionRecorder::TYPE_STATUS_CHANGED, $version->change_type);
        $this->assertSame('Invoice sent to customer', $version->reason);
        $this->assertSame(Invoice::STATUS_DRAFT, $version->changed_fields['invoice.status']['before']);
        $this->assertSame(Invoice::STATUS_SENT, $version->changed_fields['invoice.status']['after']);
    }

    // ─────────────────────────────── helpers ───────────────────────────────

    private function latest(Invoice $invoice): InvoiceVersion
    {
        return InvoiceVersion::where('invoice_id', $invoice->id)->orderByDesc('version')->firstOrFail();
    }

    private function customer(): Customer
    {
        return Customer::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'active',
        ]);
    }

    private function product(string $name, float $price): Product
    {
        return Product::create([
            'name' => $name,
            'price' => $price,
            'billing_cycle' => 'monthly',
            'show_in_order' => true,
            'only_admin' => false,
            'status' => 'active',
        ]);
    }

    private function order(Customer $customer, Product $product): Order
    {
        return Order::create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_number' => 'ORD-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'total' => 100.00,
            'status' => Order::STATUS_PENDING,
        ]);
    }

    private function invoice(string $status, int $daysOverdue): Invoice
    {
        return Invoice::create([
            'invoice_no' => 'INV-2026-'.random_int(10000, 99999),
            'customer_id' => $this->customer()->id,
            'amount' => 100.00,
            'tax' => 0,
            'total' => 100.00,
            'status' => $status,
            'due_date' => now()->subDays($daysOverdue)->toDateString(),
        ]);
    }
}
