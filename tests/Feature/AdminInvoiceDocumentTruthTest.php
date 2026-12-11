<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\InvoiceEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Document truth: an invoice states its buyer, seller and date when it is
 * raised, and keeps stating them when the master data behind it changes.
 * The document fields stay editable on settled invoices without moving money.
 */
class AdminInvoiceDocumentTruthTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsEditor()
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);
        $permissionIds = [];

        foreach (['invoices.view', 'invoices.create', 'invoices.edit'] as $name) {
            $permissionIds[] = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)])->id;
        }

        $adminRole->permissions()->syncWithoutDetaching($permissionIds);

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function customer(array $userAttributes = [], array $customerAttributes = []): Customer
    {
        $user = User::factory()->create($userAttributes);
        $user->assignRole('client');

        return Customer::create(array_merge([
            'user_id' => $user->id,
            'state_code' => '27',
            'status' => 'active',
        ], $customerAttributes));
    }

    private function invoice(int $customerId, string $status = Invoice::STATUS_SENT, array $overrides = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-2627-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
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

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(Invoice $invoice, array $overrides = []): array
    {
        return array_merge([
            'status' => $invoice->status,
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ], $overrides);
    }

    public function test_create_snapshots_the_document_truth_from_the_customer(): void
    {
        $customer = $this->customer([
            'first_name' => 'Asha',
            'last_name' => 'Rao',
            'email' => 'asha@example.com',
            'address_line1' => '1 MG Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'postcode' => '411001',
            'country' => 'India',
        ], ['tax_id' => '27AAAAA0000A1Z5']);

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'invoice_date' => '2026-05-10',
            'due_date' => '2026-05-17',
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertRedirect();

        $invoice = Invoice::where('customer_id', $customer->id)->sole();

        $this->assertSame('Asha Rao', $invoice->billing_name);
        $this->assertSame('asha@example.com', $invoice->billing_email);
        $this->assertSame('1 MG Road, Pune, Maharashtra, 411001, India', $invoice->billing_address);
        $this->assertSame($invoice->billing_address, $invoice->shipping_address);
        $this->assertSame('27AAAAA0000A1Z5', $invoice->customer_gstin);
        $this->assertSame('2026-05-10', $invoice->invoice_date->toDateString());
    }

    public function test_invoice_number_uses_the_posted_invoice_dates_financial_year(): void
    {
        $customer = $this->customer();

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'invoice_date' => '2026-03-15',
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertRedirect();

        $invoice = Invoice::where('customer_id', $customer->id)->sole();

        $this->assertStringStartsWith('INV-2526-', $invoice->invoice_no);
    }

    public function test_snapshot_survives_later_master_data_changes(): void
    {
        $customer = $this->customer([
            'first_name' => 'Asha',
            'last_name' => 'Rao',
            'email' => 'asha@example.com',
            'address_line1' => '1 MG Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'postcode' => '411001',
            'country' => 'India',
        ], ['tax_id' => '27AAAAA0000A1Z5']);

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'invoice_date' => '2026-05-10',
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertRedirect();

        $invoice = Invoice::where('customer_id', $customer->id)->sole();

        $before = [
            'billing_name' => $invoice->billing_name,
            'billing_email' => $invoice->billing_email,
            'billing_address' => $invoice->billing_address,
            'shipping_address' => $invoice->shipping_address,
            'customer_gstin' => $invoice->customer_gstin,
            'invoice_date' => $invoice->invoice_date->toDateString(),
        ];

        $customer->user->update([
            'first_name' => 'Changed',
            'last_name' => 'Name',
            'email' => 'changed@example.com',
            'address_line1' => 'Somewhere else',
        ]);
        $customer->update(['tax_id' => '29BBBBB0000B1Z5']);

        $invoice->refresh();

        $this->assertSame($before['billing_name'], $invoice->billing_name);
        $this->assertSame($before['billing_email'], $invoice->billing_email);
        $this->assertSame($before['billing_address'], $invoice->billing_address);
        $this->assertSame($before['shipping_address'], $invoice->shipping_address);
        $this->assertSame($before['customer_gstin'], $invoice->customer_gstin);
        $this->assertSame($before['invoice_date'], $invoice->invoice_date->toDateString());
    }

    public function test_a_sent_invoice_accepts_the_editable_document_fields(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'invoice_date' => '2026-07-15',
            'billing_address' => 'New address',
            'customer_gstin' => '27AAAAA0000A1Z5',
            'payment_terms' => 'Net 15',
            'reference' => 'PO-42',
            'remarks' => 'Thank you',
        ]))->assertRedirect();

        $invoice->refresh();

        $this->assertSame('2026-07-15', $invoice->invoice_date->toDateString());
        $this->assertSame('New address', $invoice->billing_address);
        $this->assertSame('27AAAAA0000A1Z5', $invoice->customer_gstin);
        $this->assertSame('Net 15', $invoice->payment_terms);
        $this->assertSame('PO-42', $invoice->reference);
        $this->assertSame('Thank you', $invoice->remarks);
    }

    public function test_a_paid_invoice_accepts_document_fields_without_moving_money(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_PAID, [
            'paid_amount' => 100.0,
            'paid_at' => now(),
            'invoice_date' => '2026-06-01',
        ]);

        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 100.0,
            'method' => 'cash',
            'status' => 'completed',
        ]);

        $dueDate = $invoice->due_date->toDateString();

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), [
            'status' => 'paid',
            'invoice_date' => '2026-08-01',
            'billing_name' => 'Asha Rao',
            'billing_email' => 'asha@example.com',
            'billing_address' => '1 MG Road',
            'shipping_address' => '2 MG Road',
            'customer_gstin' => '27AAAAA0000A1Z5',
            'payment_terms' => 'Net 30',
            'reference' => 'PO-7',
            'remarks' => 'Paid in full',
        ])->assertRedirect();

        $invoice->refresh();

        $this->assertSame('2026-08-01', $invoice->invoice_date->toDateString());
        $this->assertSame('Asha Rao', $invoice->billing_name);
        $this->assertSame('asha@example.com', $invoice->billing_email);
        $this->assertSame('1 MG Road', $invoice->billing_address);
        $this->assertSame('2 MG Road', $invoice->shipping_address);
        $this->assertSame('27AAAAA0000A1Z5', $invoice->customer_gstin);
        $this->assertSame('Net 30', $invoice->payment_terms);
        $this->assertSame('PO-7', $invoice->reference);
        $this->assertSame('Paid in full', $invoice->remarks);

        // The money did not move: no amount, paid_amount or payment row changed.
        $this->assertSame(100.0, (float) $invoice->total);
        $this->assertSame(100.0, (float) $invoice->paid_amount);
        $this->assertSame($dueDate, $invoice->due_date->toDateString());
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
    }

    public function test_invoice_date_cannot_move_to_another_financial_year(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'invoice_date' => '2026-03-15',
        ]))->assertSessionHasErrors('invoice_date');

        $this->assertSame('2026-06-01', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_hsn_sac_code_round_trips_on_lines_through_put(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0, 'hsn_sac_code' => '998314'],
            ],
        ]))->assertRedirect();

        $this->assertSame('998314', $invoice->fresh()->items()->sole()->hsn_sac_code);

        // A save that does not post the code keeps the stored one.
        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice->fresh()), $this->editPayload($invoice->fresh()))
            ->assertRedirect();

        $this->assertSame('998314', $invoice->fresh()->items()->sole()->hsn_sac_code);
    }

    public function test_place_of_supply_code_posted_on_an_unlocked_invoice_is_stored(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'place_of_supply_code' => '29',
        ]))->assertRedirect();

        $this->assertSame('29', $invoice->fresh()->place_of_supply_code);
    }

    public function test_a_malformed_invoice_date_is_a_validation_error_on_an_unlocked_invoice(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'invoice_date' => 'not-a-date',
        ]))->assertSessionHasErrors('invoice_date');

        $this->assertSame('2026-06-01', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_a_malformed_invoice_date_is_a_validation_error_on_an_amount_locked_invoice(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_PAID, [
            'paid_amount' => 100.0,
            'paid_at' => now(),
            'invoice_date' => '2026-06-01',
        ]);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), [
            'status' => 'paid',
            'invoice_date' => 'not-a-date',
        ])->assertSessionHasErrors('invoice_date');

        $this->assertSame('2026-06-01', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_a_malformed_updated_at_is_a_validation_error_not_a_crash(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'updated_at' => 'not-a-date',
        ]))->assertSessionHasErrors('updated_at');
    }

    public function test_the_invoice_email_date_token_uses_the_document_date(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-05-10']);

        // A created_at deliberately outside the document date, so the token
        // cannot pass by reading the wrong column.
        $invoice->forceFill(['created_at' => '2024-01-02 03:04:05'])->saveQuietly();

        $variables = app(InvoiceEmailService::class)->buildVariables($invoice->fresh());

        $this->assertSame('May 10, 2026', $variables['invoice_date']);
        $this->assertNotSame('Jan 2, 2024', $variables['invoice_date']);
    }

    public function test_the_show_page_prefers_the_snapshot_over_renamed_customer_details(): void
    {
        $customer = $this->customer([
            'first_name' => 'Asha',
            'last_name' => 'Rao',
            'email' => 'asha@example.com',
        ]);

        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, [
            'invoice_date' => '2026-05-10',
            'billing_name' => 'Asha Rao',
            'billing_email' => 'asha@example.com',
        ]);

        $customer->user->update([
            'first_name' => 'Renamed',
            'last_name' => 'Buyer',
            'email' => 'renamed@example.com',
        ]);

        $response = $this->actingAsEditor()->get(route('admin.invoices.show', $invoice));

        $response->assertOk();
        $response->assertSee('Asha Rao');
        $response->assertSee('asha@example.com');
        $response->assertDontSee('Renamed Buyer');
        $response->assertDontSee('renamed@example.com');
    }

    public function test_the_pdf_keeps_the_raised_billing_snapshot_after_master_data_changes(): void
    {
        $customer = $this->customer([
            'first_name' => 'Asha',
            'last_name' => 'Rao',
            'email' => 'asha@example.com',
            'address_line1' => '1 MG Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'postcode' => '411001',
            'country' => 'India',
        ], ['company' => 'Old Company Ltd', 'tax_id' => '27AAAAA0000A1Z5', 'state_code' => '27']);

        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, [
            'invoice_date' => '2026-05-10',
            'billing_name' => 'Asha Rao',
            'billing_email' => 'asha@example.com',
            'billing_address' => '1 MG Road, Pune, Maharashtra, 411001, India',
            'shipping_address' => '1 MG Road, Pune, Maharashtra, 411001, India',
            'customer_gstin' => '27AAAAA0000A1Z5',
            'place_of_supply_code' => '27',
        ]);

        $render = fn (): string => view('admin.invoices.pdf', [
            'invoice' => $invoice->fresh(),
            'gstBreakdown' => $invoice->fresh()->gst_breakdown,
        ])->render();

        $before = $render();

        $this->assertStringContainsString('Asha Rao', $before);
        $this->assertStringContainsString('asha@example.com', $before);
        $this->assertStringContainsString('1 MG Road', $before);
        $this->assertStringContainsString('27AAAAA0000A1Z5', $before);
        $this->assertStringContainsString('Place of Supply: 27', $before);

        $customer->user->update([
            'first_name' => 'Renamed',
            'last_name' => 'Buyer',
            'email' => 'renamed@example.com',
            'address_line1' => '99 New Street',
        ]);
        $customer->update([
            'company' => 'New Company Ltd',
            'tax_id' => '29BBBBB0000B1Z5',
            'state_code' => '29',
        ]);

        $after = $render();

        $this->assertStringContainsString('Asha Rao', $after);
        $this->assertStringContainsString('asha@example.com', $after);
        $this->assertStringContainsString('1 MG Road', $after);
        $this->assertStringContainsString('27AAAAA0000A1Z5', $after);
        $this->assertStringContainsString('Place of Supply: 27', $after);

        $this->assertStringNotContainsString('Renamed Buyer', $after);
        $this->assertStringNotContainsString('renamed@example.com', $after);
        $this->assertStringNotContainsString('99 New Street', $after);
        $this->assertStringNotContainsString('29BBBBB0000B1Z5', $after);
        $this->assertStringNotContainsString('New Company Ltd', $after);
    }

    public function test_a_locked_invoice_ignores_a_posted_place_of_supply_code(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_PAID, [
            'paid_amount' => 100.0,
            'paid_at' => now(),
            'invoice_date' => '2026-06-01',
            'place_of_supply_code' => '27',
        ]);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), [
            'status' => 'paid',
            'place_of_supply_code' => '29',
        ])->assertRedirect();

        $this->assertSame('27', $invoice->fresh()->place_of_supply_code);
    }

    public function test_a_locked_invoice_with_no_invoice_date_stays_null_when_a_blank_date_is_posted(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_PAID, [
            'paid_amount' => 100.0,
            'paid_at' => now(),
        ]);

        $this->assertNull($invoice->invoice_date);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), [
            'status' => 'paid',
            'invoice_date' => '',
        ])->assertRedirect();

        $this->assertNull($invoice->fresh()->invoice_date);
    }

    public function test_clearing_the_hsn_sac_code_on_a_line_clears_the_stored_code(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);
        $invoice->items()->sole()->update(['hsn_sac_code' => '998314']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0, 'hsn_sac_code' => ''],
            ],
        ]))->assertRedirect();

        $this->assertNull($invoice->fresh()->items()->sole()->hsn_sac_code);
    }

    public function test_omitting_the_hsn_sac_code_on_a_line_keeps_the_stored_code(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, Invoice::STATUS_SENT, ['invoice_date' => '2026-06-01']);
        $invoice->items()->sole()->update(['hsn_sac_code' => '998314']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ]))->assertRedirect();

        $this->assertSame('998314', $invoice->fresh()->items()->sole()->hsn_sac_code);
    }
}
