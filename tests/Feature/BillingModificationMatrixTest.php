<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\FinancialPeriod;
use App\Models\GstSetting;
use App\Models\Invoice;
use App\Models\InvoiceVersion;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use App\Services\Billing\BillingService;
use App\Services\Billing\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The comprehensive modification matrix of the billing engine.
 *
 * Each row combines a payment state, a GST mode, a statutory reporting state,
 * a financial period state and one change (or adjustment workflow), then
 * asserts the engine's invariants after the operation:
 *
 *  - on success: total = line totals + tax - discount, 0 <= paid_amount <=
 *    total, active allocations sum to paid_amount, pre-existing payment rows
 *    are byte-identical, customer credit never goes negative, every journal
 *    entry balances, and a direct edit appends an invoice version;
 *
 *  - on refusal: the invoice's money snapshot is unchanged and no payment,
 *    allocation, wallet or version row was written.
 *
 * Rows are independent: every one builds its own customer, invoice, payments
 * and permissions inside the RefreshDatabase transaction.
 */
final class BillingModificationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICE_DATE = '2026-05-10';

    /**
     * Per-row defaults, so each matrix row only states what it changes.
     *
     * @var array<string, mixed>
     */
    private const DEFAULTS = [
        'payments' => 'none',
        'gst' => 'off',
        'statutory' => 'none',
        'period' => 'open',
        'period_range' => 'fy',
        'change' => 'notes',
        'workflow' => 'edit',
        'outcome' => 'allowed',
        'error' => null,
        'can_reopen' => false,
        'status' => Invoice::STATUS_SENT,
        'invoice_date' => self::INVOICE_DATE,
        'target_date' => null,
        'unit_price' => null,
        'terminal' => null,
        'note_amount' => null,
        'move_credit' => true,
        'restore_amounts' => false,
        'gst_after' => null,
        'total_moves' => null,
        'expect_credit' => null,
        'expect_no_new_payment' => false,
    ];

    /**
     * The matrix rows.
     *
     * Dimensions per row: payments (none / partial / full / multiple /
     * overpaid), gst (off / intra / inter), statutory (none / gstr1 / irn),
     * period (open / locked), change, workflow and expected outcome.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function modificationMatrix(): array
    {
        $rows = [
            // ─── Sent invoices, every change type ────────────────────────
            'sent: line price increase' => [
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'sent: line price decrease' => [
                'change' => 'line_decrease',
                'total_moves' => 'down',
            ],
            'sent: line replacement' => [
                'change' => 'line_replacement',
                'total_moves' => 'same',
            ],
            'sent: discount change' => [
                'change' => 'discount',
                'total_moves' => 'down',
            ],
            'sent: invoice date within the same financial year' => [
                'change' => 'date_same_fy',
                'total_moves' => 'same',
            ],
            'sent: invoice date across financial years is refused' => [
                'change' => 'date_cross_fy',
                'outcome' => 'refused',
                'error' => 'invoice_date',
            ],
            'sent: notes only with the stored lines resubmitted' => [
                'change' => 'notes',
                'total_moves' => 'same',
            ],

            // ─── Draft invoices, every change type ───────────────────────
            'draft: line price increase' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'draft: line price decrease' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'line_decrease',
                'total_moves' => 'down',
            ],
            'draft: line replacement' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'line_replacement',
                'total_moves' => 'same',
            ],
            'draft: discount change' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'discount',
                'total_moves' => 'down',
            ],
            'draft: invoice date within the same financial year' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'date_same_fy',
                'total_moves' => 'same',
            ],
            'draft: invoice date across financial years is refused' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'date_cross_fy',
                'outcome' => 'refused',
                'error' => 'invoice_date',
            ],
            'draft: notes only with the stored lines resubmitted' => [
                'status' => Invoice::STATUS_DRAFT,
                'change' => 'notes',
                'total_moves' => 'same',
            ],

            // ─── GST modes after an edit ─────────────────────────────────
            'GST intra-state: line increase recomputes CGST and SGST' => [
                'gst' => 'intra',
                'change' => 'line_increase',
                'gst_after' => 'intra',
                'total_moves' => 'up',
            ],
            'GST inter-state: line increase recomputes IGST' => [
                'gst' => 'inter',
                'change' => 'line_increase',
                'gst_after' => 'inter',
                'total_moves' => 'up',
            ],
            'GST off: line decrease stays tax free' => [
                'gst' => 'off',
                'change' => 'line_decrease',
                'total_moves' => 'down',
            ],
            'GST intra-state, partial payment: line decrease' => [
                'gst' => 'intra',
                'payments' => 'partial',
                'change' => 'line_decrease',
                'gst_after' => 'intra',
                'total_moves' => 'down',
            ],
            'GST inter-state, partial payment: line increase' => [
                'gst' => 'inter',
                'payments' => 'partial',
                'change' => 'line_increase',
                'gst_after' => 'inter',
                'total_moves' => 'up',
            ],
            'GST intra-state, fully paid: line increase' => [
                'gst' => 'intra',
                'payments' => 'full',
                'change' => 'line_increase',
                'gst_after' => 'intra',
                'total_moves' => 'up',
            ],

            // ─── Partial payments ────────────────────────────────────────
            'partial payment: line increase keeps the payment and raises the due' => [
                'payments' => 'partial',
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'partial payment: deep line decrease settles the invoice and credits the rest' => [
                'payments' => 'partial',
                'change' => 'line_decrease',
                'unit_price' => 200.0,
                'total_moves' => 'down',
                'expect_credit' => 200.0,
            ],
            'partial payment: line replacement' => [
                'payments' => 'partial',
                'change' => 'line_replacement',
                'total_moves' => 'same',
            ],
            'partial payment: discount change' => [
                'payments' => 'partial',
                'change' => 'discount',
                'total_moves' => 'down',
            ],
            'partial payment: notes only keeps the money untouched' => [
                'payments' => 'partial',
                'change' => 'notes',
                'total_moves' => 'same',
            ],

            // ─── Fully paid invoices ─────────────────────────────────────
            'fully paid: line increase reopens the balance as partial' => [
                'payments' => 'full',
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'fully paid: line decrease releases the difference as credit' => [
                'payments' => 'full',
                'change' => 'line_decrease',
                'total_moves' => 'down',
                'expect_credit' => 200.0,
            ],
            'fully paid: line replacement' => [
                'payments' => 'full',
                'change' => 'line_replacement',
                'total_moves' => 'same',
            ],
            'fully paid: discount change' => [
                'payments' => 'full',
                'change' => 'discount',
                'total_moves' => 'down',
            ],
            'fully paid: invoice date within the same financial year' => [
                'payments' => 'full',
                'change' => 'date_same_fy',
                'total_moves' => 'same',
            ],
            'fully paid: invoice date across financial years is refused' => [
                'payments' => 'full',
                'change' => 'date_cross_fy',
                'outcome' => 'refused',
                'error' => 'invoice_date',
            ],
            'fully paid: notes only' => [
                'payments' => 'full',
                'change' => 'notes',
                'total_moves' => 'same',
            ],

            // ─── Multiple payments ──────────────────────────────────────
            'multiple payments: line increase' => [
                'payments' => 'multiple',
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'multiple payments: line decrease releases the newest allocation first' => [
                'payments' => 'multiple',
                'change' => 'line_decrease',
                'unit_price' => 400.0,
                'total_moves' => 'down',
            ],
            'multiple payments: line replacement' => [
                'payments' => 'multiple',
                'change' => 'line_replacement',
                'total_moves' => 'same',
            ],

            // ─── Overpaid invoices ──────────────────────────────────────
            'overpaid: line decrease does not credit the overpayment twice' => [
                'payments' => 'overpaid',
                'change' => 'line_decrease',
                'total_moves' => 'down',
                'expect_credit' => 400.0,
            ],
            'overpaid: line increase' => [
                'payments' => 'overpaid',
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'overpaid: discount change' => [
                'payments' => 'overpaid',
                'change' => 'discount',
                'total_moves' => 'down',
            ],

            // ─── Terminal invoices ──────────────────────────────────────
            'void: line change is refused' => [
                'terminal' => Invoice::STATUS_VOID,
                'change' => 'line_increase',
                'outcome' => 'refused',
                'error' => 'items',
            ],
            'cancelled: line change is refused' => [
                'terminal' => Invoice::STATUS_CANCELLED,
                'change' => 'line_decrease',
                'outcome' => 'refused',
                'error' => 'items',
            ],
            'refunded: discount change is refused' => [
                'terminal' => Invoice::STATUS_REFUNDED,
                'change' => 'discount',
                'outcome' => 'refused',
                'error' => 'items',
            ],
            'void: notes only is allowed' => [
                'terminal' => Invoice::STATUS_VOID,
                'change' => 'notes',
                'total_moves' => 'same',
            ],

            // ─── GSTR-1 reported ────────────────────────────────────────
            'GSTR-1 reported: line change is refused with the gst error' => [
                'statutory' => 'gstr1',
                'change' => 'line_increase',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'GSTR-1 reported: discount change is refused with the gst error' => [
                'statutory' => 'gstr1',
                'change' => 'discount',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'GSTR-1 reported: invoice date change is refused with the gst error' => [
                'statutory' => 'gstr1',
                'change' => 'date_same_fy',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'GSTR-1 reported: notes only is allowed' => [
                'statutory' => 'gstr1',
                'change' => 'notes',
                'total_moves' => 'same',
            ],
            'GSTR-1 reported, fully paid: line replacement is refused' => [
                'statutory' => 'gstr1',
                'payments' => 'full',
                'change' => 'line_replacement',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'GSTR-1 reported: place of supply change is refused' => [
                'statutory' => 'gstr1',
                'change' => 'place_of_supply',
                'outcome' => 'refused',
                'error' => 'gst',
            ],

            // ─── IRN generated ─────────────────────────────────────────
            'IRN generated: line change is refused with the gst error' => [
                'statutory' => 'irn',
                'change' => 'line_increase',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'IRN generated: discount change is refused with the gst error' => [
                'statutory' => 'irn',
                'change' => 'discount',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'IRN generated: invoice date change is refused with the gst error' => [
                'statutory' => 'irn',
                'change' => 'date_same_fy',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'IRN generated: notes only is allowed' => [
                'statutory' => 'irn',
                'change' => 'notes',
                'total_moves' => 'same',
            ],
            'IRN generated: customer GSTIN change is refused' => [
                'statutory' => 'irn',
                'change' => 'customer_gstin',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'IRN generated: billing name change is refused' => [
                'statutory' => 'irn',
                'change' => 'billing_name',
                'outcome' => 'refused',
                'error' => 'gst',
            ],
            'IRN generated, fully paid: line replacement is refused' => [
                'statutory' => 'irn',
                'payments' => 'full',
                'change' => 'line_replacement',
                'outcome' => 'refused',
                'error' => 'gst',
            ],

            // ─── Locked financial period ───────────────────────────────
            'locked period: line change is refused with the period error' => [
                'period' => 'locked',
                'change' => 'line_increase',
                'outcome' => 'refused',
                'error' => 'period',
            ],
            'locked period: invoice date change is refused with the period error' => [
                'period' => 'locked',
                'change' => 'date_same_fy',
                'outcome' => 'refused',
                'error' => 'period',
            ],
            'locked period: discount change is refused with the period error' => [
                'period' => 'locked',
                'change' => 'discount',
                'outcome' => 'refused',
                'error' => 'period',
            ],
            'locked period: notes only is allowed' => [
                'period' => 'locked',
                'payments' => 'full',
                'change' => 'notes',
                'total_moves' => 'same',
            ],
            'locked period, accounting.reopen_period: line change is allowed' => [
                'period' => 'locked',
                'can_reopen' => true,
                'change' => 'line_increase',
                'total_moves' => 'up',
            ],
            'locked period: moving the invoice date into it is refused' => [
                'period' => 'locked',
                'period_range' => 'q1',
                'invoice_date' => '2026-08-15',
                'target_date' => '2026-05-10',
                'change' => 'date_same_fy',
                'outcome' => 'refused',
                'error' => 'period',
            ],

            // ─── Credit note application ───────────────────────────────
            'credit note on an unpaid invoice reduces the receivable' => [
                'workflow' => 'credit_note',
                'note_amount' => 300.0,
                'expect_credit' => 0.0,
            ],
            'credit note larger than the due settles it and credits the excess' => [
                'workflow' => 'credit_note',
                'note_amount' => 1500.0,
                'expect_credit' => 500.0,
            ],
            'credit note on a fully paid invoice credits the wallet without a payment' => [
                'payments' => 'full',
                'workflow' => 'credit_note',
                'note_amount' => 300.0,
                'expect_credit' => 300.0,
                'expect_no_new_payment' => true,
            ],
            'credit note on a partially paid invoice' => [
                'payments' => 'partial',
                'workflow' => 'credit_note',
                'note_amount' => 300.0,
                'expect_credit' => 0.0,
            ],
            'credit note with GST splits into CGST and SGST' => [
                'gst' => 'intra',
                'workflow' => 'credit_note',
                'note_amount' => 500.0,
                'expect_credit' => 0.0,
            ],
            'credit note cannot be applied to a void invoice' => [
                'terminal' => Invoice::STATUS_VOID,
                'workflow' => 'credit_note',
                'note_amount' => 300.0,
                'outcome' => 'refused',
                'error' => 'invoice',
            ],

            // ─── Debit note application ────────────────────────────────
            'debit note creates a linked supplementary invoice' => [
                'workflow' => 'debit_note',
                'note_amount' => 500.0,
            ],
            'debit note with intra-state GST carries CGST and SGST' => [
                'gst' => 'intra',
                'workflow' => 'debit_note',
                'note_amount' => 500.0,
            ],
            'debit note with inter-state GST carries IGST' => [
                'gst' => 'inter',
                'workflow' => 'debit_note',
                'note_amount' => 500.0,
            ],
            'debit note cannot be applied to a cancelled invoice' => [
                'terminal' => Invoice::STATUS_CANCELLED,
                'workflow' => 'debit_note',
                'note_amount' => 500.0,
                'outcome' => 'refused',
                'error' => 'invoice',
            ],

            // ─── Refund ────────────────────────────────────────────────
            'refund of a fully paid invoice credits the customer wallet' => [
                'payments' => 'full',
                'workflow' => 'refund',
                'expect_credit' => 1000.0,
            ],
            'refund of a partially paid invoice is refused' => [
                'payments' => 'partial',
                'workflow' => 'refund',
                'outcome' => 'refused',
                'error' => 'refund',
            ],
            'refund of an unpaid invoice is refused' => [
                'workflow' => 'refund',
                'outcome' => 'refused',
                'error' => 'refund',
            ],

            // ─── Customer transfer ─────────────────────────────────────
            'customer transfer: unpaid invoice moves and GST flips from intra to inter' => [
                'gst' => 'intra',
                'workflow' => 'transfer',
                'gst_after' => 'inter',
            ],
            'customer transfer: paid invoice keeps its payment rows' => [
                'payments' => 'full',
                'workflow' => 'transfer',
            ],
            'customer transfer: overpayment credit moves with the invoice' => [
                'payments' => 'overpaid',
                'workflow' => 'transfer',
            ],
            'customer transfer of a void invoice is refused' => [
                'terminal' => Invoice::STATUS_VOID,
                'workflow' => 'transfer',
                'outcome' => 'refused',
                'error' => 'invoice',
            ],

            // ─── Restore ───────────────────────────────────────────────
            'restore document fields on a sent invoice' => [
                'workflow' => 'restore_document',
            ],
            'restore document fields on a fully paid invoice' => [
                'payments' => 'full',
                'workflow' => 'restore_document',
            ],
            'restore amounts on a fully paid invoice settles against the payments' => [
                'payments' => 'full',
                'workflow' => 'restore_amounts',
                'restore_amounts' => true,
            ],
            'restore amounts on a void invoice is refused' => [
                'terminal' => Invoice::STATUS_VOID,
                'workflow' => 'restore_amounts',
                'restore_amounts' => true,
                'outcome' => 'refused',
                'error' => 'restore',
            ],
            'restore document fields on a void invoice is allowed' => [
                'terminal' => Invoice::STATUS_VOID,
                'workflow' => 'restore_document',
            ],
            'restore of an invoice date across financial years is refused' => [
                'invoice_date' => '2026-03-31',
                'change' => 'date_cross_fy',
                'workflow' => 'restore_document',
                'outcome' => 'refused',
                'error' => 'invoice_date',
            ],
        ];

        // PHPUnit passes a string-keyed dataset array as named arguments. Each
        // row is wrapped in a positional list so the row arrives as the test's
        // single array parameter; array_map keeps the dataset names.
        return array_map(static fn (array $row): array => [$row], $rows);
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    #[DataProvider('modificationMatrix')]
    public function test_the_billing_modification_matrix(array $scenario): void
    {
        $s = array_merge(self::DEFAULTS, $scenario);

        $this->actingAsEditor((bool) $s['can_reopen']);
        $this->configureGst((string) $s['gst']);

        $customer = $this->customer($s['gst'] === 'inter' ? '29' : '27');
        $invoice = $this->billedInvoice($s, $customer);

        $note = $this->setUpAdjustment($s, $invoice);
        $version = $this->setUpRestoreVersion($s, $invoice);

        $this->setUpPayments($s, $invoice);
        $this->setUpStatutory($s, $invoice);
        $this->setUpPeriod($s);

        if ($s['terminal'] !== null) {
            $invoice->update(['status' => $s['terminal']]);
        }

        $target = $s['workflow'] === 'transfer' ? $this->customer('29') : null;

        $before = $this->captureState($invoice);

        $response = $this->perform($s, $invoice, $note, $version, $target);

        if ($s['outcome'] === 'refused') {
            $response->assertSessionHasErrors((string) $s['error']);
            $this->assertRefusalChangedNothing($before, $invoice);

            if ($note !== null) {
                $this->assertSame(BillingAdjustment::STATUS_ISSUED, $note->fresh()->status);
            }

            return;
        }

        $response->assertSessionHasNoErrors();
        $this->assertSuccessInvariants($s, $before, $invoice, $customer, $note, $target);
    }

    // ─── World setup ────────────────────────────────────────────────

    private function actingAsEditor(bool $canReopenPeriod): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        $permissions = [
            'invoices.view',
            'invoices.create',
            'invoices.edit',
            'invoice.edit_paid',
            'invoice.change_customer',
            'invoice.change_tax',
            'invoice.restore',
            'invoice.credit_note',
            'invoice.debit_note',
            'payments.create',
            'payments.view',
        ];

        if ($canReopenPeriod) {
            $permissions[] = 'accounting.reopen_period';
        }

        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
            $adminRole->permissions()->syncWithoutDetaching($permission->id);
        }

        // The seeded admin role holds every permission, reopen included.
        // Strip it unless the row grants it, so the period gate is real.
        if (! $canReopenPeriod) {
            $reopen = Permission::where('name', 'accounting.reopen_period')->first();

            if ($reopen !== null) {
                $adminRole->permissions()->detach($reopen->id);
            }
        }

        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function configureGst(string $mode): void
    {
        GstSetting::firstOrNew([])->fill([
            'legal_name' => 'Acme Hosting Pvt Ltd',
            'state_code' => '27',
            'state_name' => 'Maharashtra',
            'cgst_rate' => 9.00,
            'sgst_rate' => 9.00,
            'igst_rate' => 18.00,
            'enabled' => $mode !== 'off',
            'tax_mode' => 'global',
        ])->save();
    }

    private function customer(string $stateCode): Customer
    {
        $user = User::factory()->create();
        $user->assignRole('client');

        return Customer::create([
            'user_id' => $user->id,
            'company' => 'Acme Hosting',
            'state_code' => $stateCode,
            'status' => 'active',
            'credit' => 0,
        ]);
    }

    /**
     * An invoice raised through the billing engine, so its lines and versions
     * exist the way the application writes them.
     *
     * @param  array<string, mixed>  $s
     */
    private function billedInvoice(array $s, Customer $customer): Invoice
    {
        return app(BillingService::class)->createWithItems([
            'customer_id' => $customer->id,
            'amount' => 1000.0,
            'status' => $s['status'],
            'invoice_date' => $s['invoice_date'],
            'due_date' => now()->addDays(7)->toDateString(),
            'reference' => 'REF-ORIGINAL',
        ], [
            ['description' => 'Managed hosting', 'quantity' => 1, 'unit_price' => 1000.0, 'total' => 1000.0],
        ], $customer->state_code);
    }

    /**
     * Create and issue the credit/debit note a note workflow applies.
     *
     * @param  array<string, mixed>  $s
     */
    private function setUpAdjustment(array $s, Invoice $invoice): ?BillingAdjustment
    {
        if (! in_array($s['workflow'], ['credit_note', 'debit_note'], true)) {
            return null;
        }

        $service = app(BillingAdjustmentService::class);

        $note = $service->create(
            $invoice,
            $s['workflow'] === 'credit_note' ? BillingAdjustment::TYPE_CREDIT : BillingAdjustment::TYPE_DEBIT,
            ['adjustment_date' => self::INVOICE_DATE],
            [['description' => 'Matrix adjustment line', 'quantity' => 1, 'unit_price' => (float) $s['note_amount']]],
        );

        return $service->issue($note);
    }

    /**
     * Produce a second version and return the first one, which the restore
     * workflow brings back.
     *
     * @param  array<string, mixed>  $s
     */
    private function setUpRestoreVersion(array $s, Invoice $invoice): ?InvoiceVersion
    {
        if (! in_array($s['workflow'], ['restore_document', 'restore_amounts'], true)) {
            return null;
        }

        $version = InvoiceVersion::where('invoice_id', $invoice->id)->where('version', 1)->firstOrFail();
        $line = $invoice->items()->orderBy('id')->firstOrFail();

        $unitPrice = $s['workflow'] === 'restore_amounts' ? 500.0 : (float) $line->unit_price;

        $overrides = [
            'amount' => round((int) $line->quantity * $unitPrice, 2),
            'status' => $invoice->status,
            'due_date' => $invoice->due_date?->toDateString(),
        ];

        if ($s['change'] === 'date_cross_fy') {
            $overrides['invoice_date'] = self::INVOICE_DATE;
        } else {
            $overrides['reference'] = 'REF-CHANGED';
        }

        app(BillingService::class)->updateWithItems($invoice, $overrides, [
            [
                'id' => $line->id,
                'description' => $line->description,
                'quantity' => (int) $line->quantity,
                'unit_price' => $unitPrice,
                'total' => round((int) $line->quantity * $unitPrice, 2),
            ],
        ], null, 'Matrix setup edit');

        return $version;
    }

    /**
     * Record the payments the row's payment state describes.
     *
     * @param  array<string, mixed>  $s
     */
    private function setUpPayments(array $s, Invoice $invoice): void
    {
        $invoice->refresh();
        $total = (float) $invoice->total;
        $billing = app(BillingService::class);

        switch ($s['payments']) {
            case 'partial':
                $billing->recordPayment($invoice->id, round($total * 0.4, 2), 'bank_transfer');
                break;

            case 'full':
                $billing->recordPayment($invoice->id, $total, 'bank_transfer');
                break;

            case 'multiple':
                $billing->recordPayment($invoice->id, round($total * 0.3, 2), 'bank_transfer');
                $billing->recordPayment($invoice->id, round($total * 0.3, 2), 'bank_transfer');
                break;

            case 'overpaid':
                $billing->recordPayment($invoice->id, round($total + 200.0, 2), 'bank_transfer');
                break;
        }
    }

    /**
     * Mark the invoice as carried by GSTR-1 or as holding a generated IRN.
     *
     * @param  array<string, mixed>  $s
     */
    private function setUpStatutory(array $s, Invoice $invoice): void
    {
        if ($s['statutory'] === 'gstr1') {
            $invoice->update([
                'gstr1_period' => '2026-05',
                'gstr1_status' => 'reported',
                'gstr1_reported_at' => now(),
            ]);
        }

        if ($s['statutory'] === 'irn') {
            $invoice->update([
                'irn' => str_repeat('a', 64),
                'irn_status' => 'generated',
                'ack_no' => '112233445566778',
                'ack_date' => now(),
                'irn_generated_at' => now(),
            ]);
        }
    }

    /**
     * Create the financial period row the row's period state describes.
     *
     * @param  array<string, mixed>  $s
     */
    private function setUpPeriod(array $s): void
    {
        if ($s['period'] === 'open') {
            FinancialPeriod::create([
                'name' => 'FY 2026-27',
                'start_date' => '2026-04-01',
                'end_date' => '2027-03-31',
                'status' => FinancialPeriod::STATUS_OPEN,
            ]);

            return;
        }

        $quarter = $s['period_range'] === 'q1';

        FinancialPeriod::create([
            'name' => $quarter ? 'Q1 FY 2026-27' : 'FY 2026-27',
            'start_date' => $quarter ? '2026-04-01' : '2026-04-01',
            'end_date' => $quarter ? '2026-06-30' : '2027-03-31',
            'status' => FinancialPeriod::STATUS_LOCKED,
        ]);
    }

    // ─── Operation ─────────────────────────────────────────────────

    /**
     * Run the row's operation through its real entry point (the admin route).
     *
     * @param  array<string, mixed>  $s
     */
    private function perform(array $s, Invoice $invoice, ?BillingAdjustment $note, ?InvoiceVersion $version, ?Customer $target): TestResponse
    {
        $invoice = $invoice->fresh();

        return match ($s['workflow']) {
            'edit' => $this->put(route('admin.invoices.update', $invoice), $this->editPayload($s, $invoice)),

            'credit_note', 'debit_note' => $this->post(
                route('admin.invoices.adjustments.apply', [$invoice, $note]),
            ),

            'refund' => $this->post(route('admin.invoices.refund', $invoice), ['reason' => 'Matrix refund']),

            'transfer' => $this->post(route('admin.invoices.transfer', $invoice), [
                'customer_id' => $target?->id,
                'reason' => 'Matrix transfer',
                'move_credit' => $s['move_credit'] ? 1 : 0,
            ]),

            'restore_document', 'restore_amounts' => $this->post(
                route('admin.invoices.history.restore', [$invoice, $version]),
                ['reason' => 'Matrix restore', 'restore_amounts' => $s['restore_amounts'] ? 1 : 0],
            ),
        };
    }

    /**
     * The edit payload the row's change describes.
     *
     * Items are posted for every financial change, and also for document-only
     * changes on a live invoice without payments, where the form requires
     * them. A GST-locked or terminal invoice keeps its document-only rules,
     * so posting items there would be the very violation under test.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function editPayload(array $s, Invoice $invoice): array
    {
        $line = $invoice->items()->orderBy('id')->firstOrFail();
        $price = (float) $line->unit_price;
        $change = (string) $s['change'];

        $gstLocked = $invoice->isGstLocked();
        $terminal = ! $invoice->isFinanciallyEditable();
        $settlementRequired = ! $gstLocked && ! $terminal && ! $invoice->hasPayments();

        $financialChanges = ['line_increase', 'line_decrease', 'line_replacement', 'discount'];
        $documentChanges = ['date_same_fy', 'date_cross_fy', 'notes'];

        $includeItems = in_array($change, $financialChanges, true)
            || ($settlementRequired && in_array($change, $documentChanges, true));

        $payload = [
            'status' => $invoice->status,
            'edit_reason' => 'Matrix edit: '.$change,
        ];

        if ($includeItems) {
            $item = [
                'id' => $line->id,
                'description' => $line->description,
                'quantity' => (int) $line->quantity,
                'unit_price' => $price,
            ];

            if ($change === 'line_increase') {
                $item['unit_price'] = $price + 200.0;
            } elseif ($change === 'line_decrease') {
                $item['unit_price'] = max(0.0, $price - 200.0);
            } elseif ($change === 'line_replacement') {
                $item = ['id' => $line->id, 'description' => 'Replaced managed hosting', 'quantity' => 2, 'unit_price' => 500.0];
            }

            if ($s['unit_price'] !== null) {
                $item['unit_price'] = (float) $s['unit_price'];
            }

            $payload['items'] = [$item];
        }

        if ($change === 'discount') {
            $payload['discount'] = 100.0;
        }

        if (in_array($change, ['date_same_fy', 'date_cross_fy'], true)) {
            $payload['invoice_date'] = $s['target_date']
                ?? ($change === 'date_cross_fy' ? '2026-03-15' : '2026-06-15');
        }

        if ($change === 'notes') {
            $payload['notes'] = 'Matrix internal note';
        }

        if ($change === 'customer_gstin') {
            $payload['customer_gstin'] = '29BBBBB0000B1Z5';
        }

        if ($change === 'billing_name') {
            $payload['billing_name'] = 'Renamed Buyer';
        }

        if ($change === 'place_of_supply') {
            $payload['place_of_supply_code'] = '29';
        }

        return $payload;
    }

    // ─── State capture and invariants ──────────────────────────────

    /**
     * The invoice snapshot plus every money-ledger row, captured before the
     * operation so a refusal can prove nothing moved.
     *
     * @return array<string, mixed>
     */
    private function captureState(Invoice $invoice): array
    {
        $invoice->refresh();

        return [
            'invoice' => $this->invoiceSnapshot($invoice),
            'payments' => Payment::query()->orderBy('id')->get()->map(fn (Payment $payment): array => $payment->getAttributes())->all(),
            'allocations' => PaymentAllocation::query()->orderBy('id')->get()->map(fn (PaymentAllocation $allocation): array => $allocation->getAttributes())->all(),
            'payment_count' => Payment::count(),
            'allocation_count' => PaymentAllocation::count(),
            'wallet_count' => CustomerWallet::count(),
            'version_count' => InvoiceVersion::where('invoice_id', $invoice->id)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceSnapshot(Invoice $invoice): array
    {
        return [
            'status' => (string) $invoice->status,
            'amount' => round((float) $invoice->amount, 2),
            'tax' => round((float) $invoice->tax, 2),
            'discount' => round((float) $invoice->discount, 2),
            'total' => round((float) $invoice->total, 2),
            'paid_amount' => round((float) $invoice->paid_amount, 2),
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'customer_id' => $invoice->customer_id !== null ? (int) $invoice->customer_id : null,
        ];
    }

    /**
     * A refused operation changed no invoice field and wrote no row.
     *
     * @param  array<string, mixed>  $before
     */
    private function assertRefusalChangedNothing(array $before, Invoice $invoice): void
    {
        $invoice->refresh();

        $this->assertSame($before['invoice'], $this->invoiceSnapshot($invoice), 'A refused operation must not change the invoice.');
        $this->assertSame($before['payments'], Payment::query()->orderBy('id')->get()->map(fn (Payment $payment): array => $payment->getAttributes())->all(), 'A refused operation must not write a payment.');
        $this->assertSame($before['allocations'], PaymentAllocation::query()->orderBy('id')->get()->map(fn (PaymentAllocation $allocation): array => $allocation->getAttributes())->all(), 'A refused operation must not write an allocation.');
        $this->assertSame($before['wallet_count'], CustomerWallet::count(), 'A refused operation must not write a wallet row.');
        $this->assertSame($before['version_count'], InvoiceVersion::where('invoice_id', $invoice->id)->count(), 'A refused operation must not write a version.');
    }

    /**
     * The invariants every successful operation must keep.
     *
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $before
     */
    private function assertSuccessInvariants(array $s, array $before, Invoice $invoice, Customer $customer, ?BillingAdjustment $note, ?Customer $target): void
    {
        $invoice->refresh();

        $total = round((float) $invoice->total, 2);
        $lineSum = round((float) $invoice->items()->sum('total'), 2);
        $paid = round((float) $invoice->paid_amount, 2);

        $this->assertEqualsWithDelta(
            round($lineSum + (float) $invoice->tax - (float) $invoice->discount, 2),
            $total,
            0.011,
            'The stored total must equal the line totals plus tax minus discount.'
        );

        $this->assertGreaterThanOrEqual(0.0, $paid, 'paid_amount must never be negative.');
        $this->assertLessThanOrEqual($total + 0.001, $paid, 'paid_amount must never exceed total.');

        if (PaymentAllocation::where('invoice_id', $invoice->id)->exists()) {
            $this->assertEqualsWithDelta(
                $paid,
                app(PaymentAllocationService::class)->appliedTo($invoice),
                0.011,
                'Active payment allocations must sum to paid_amount.'
            );
        }

        $this->assertGreaterThanOrEqual(0.0, (float) $customer->fresh()->credit, 'Customer credit must never go negative.');

        foreach (JournalEntry::query()->with('lines')->get() as $entry) {
            $this->assertEqualsWithDelta(
                (float) $entry->lines->sum('debit'),
                (float) $entry->lines->sum('credit'),
                0.005,
                "Journal entry {$entry->entry_no} must balance."
            );
        }

        foreach ($before['payments'] as $attributes) {
            $this->assertSame(
                $attributes,
                Payment::findOrFail($attributes['id'])->getAttributes(),
                'A pre-existing payment row must never be rewritten.'
            );
        }

        $delta = round($total - (float) $before['invoice']['total'], 2);

        if ($s['workflow'] === 'edit' && $s['total_moves'] === 'up') {
            $this->assertGreaterThan(0.0, $delta, 'The edit must raise the total.');
        } elseif ($s['workflow'] === 'edit' && $s['total_moves'] === 'down') {
            $this->assertLessThan(0.0, $delta, 'The edit must lower the total.');
        } elseif ($s['workflow'] === 'edit' && $s['total_moves'] === 'same') {
            $this->assertEqualsWithDelta(0.0, $delta, 0.011, 'The edit must keep the total.');
        }

        if ($s['gst_after'] !== null) {
            $this->assertGstSplit($invoice, (string) $s['gst_after']);
        }

        if ($s['expect_credit'] !== null) {
            $this->assertEqualsWithDelta((float) $s['expect_credit'], (float) $customer->fresh()->credit, 0.011, 'Unexpected customer credit.');
        }

        if ($s['expect_no_new_payment']) {
            $this->assertSame($before['payment_count'], Payment::count(), 'No payment should be recorded.');
        }

        if (in_array($s['workflow'], ['edit', 'restore_document', 'restore_amounts', 'transfer', 'refund'], true)) {
            $this->assertGreaterThan(
                $before['version_count'],
                InvoiceVersion::where('invoice_id', $invoice->id)->count(),
                'The change must append an invoice version.'
            );
        }

        if ($note !== null) {
            $note->refresh();
        }

        if ($s['workflow'] === 'debit_note' && $note !== null) {
            $this->assertSame(BillingAdjustment::STATUS_APPLIED, $note->status);
            $this->assertNotNull($note->linked_invoice_id);

            $supplementary = Invoice::findOrFail($note->linked_invoice_id);

            $this->assertSame($invoice->id, (int) $supplementary->amendment_of_invoice_id);
            $this->assertEqualsWithDelta((float) $note->total, (float) $supplementary->total, 0.011);
            $this->assertSame(Invoice::STATUS_SENT, $supplementary->status);

            if ($s['gst'] === 'intra') {
                $this->assertGstSplit($supplementary, 'intra');
            } elseif ($s['gst'] === 'inter') {
                $this->assertGstSplit($supplementary, 'inter');
            }
        }

        if ($s['workflow'] === 'credit_note' && $note !== null) {
            $this->assertSame(BillingAdjustment::STATUS_APPLIED, $note->status);
        }

        if ($s['workflow'] === 'transfer' && $target !== null) {
            $this->assertSame($target->id, (int) $invoice->customer_id, 'The invoice must belong to the target customer.');

            if ($s['payments'] === 'overpaid') {
                $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->credit, 0.011);
                $this->assertEqualsWithDelta(200.0, (float) $target->fresh()->credit, 0.011);
            }
        }

        if ($s['workflow'] === 'refund') {
            $this->assertSame(Invoice::STATUS_REFUNDED, $invoice->status);
        }

        if ($s['payments'] === 'multiple' && $s['change'] === 'line_decrease' && $s['workflow'] === 'edit') {
            $this->assertNewestAllocationReleasedFirst($before, $invoice);
        }
    }

    /**
     * The release consumes the newest allocation first and leaves the oldest
     * one untouched.
     *
     * @param  array<string, mixed>  $before
     */
    private function assertNewestAllocationReleasedFirst(array $before, Invoice $invoice): void
    {
        $allocations = array_values($before['allocations']);

        $this->assertNotSame([], $allocations);

        $oldest = PaymentAllocation::findOrFail($allocations[0]['id']);
        $newest = PaymentAllocation::findOrFail($allocations[array_key_last($allocations)]['id']);

        $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $oldest->status);
        $this->assertEqualsWithDelta((float) $allocations[0]['amount'], (float) $oldest->amount, 0.011);
        $this->assertSame(PaymentAllocation::STATUS_REVERSED, $newest->status);
        $this->assertEqualsWithDelta(400.0, app(PaymentAllocationService::class)->appliedTo($invoice), 0.011);
    }

    private function assertGstSplit(Invoice $invoice, string $type): void
    {
        $invoice->refresh();

        if ($type === 'intra') {
            $this->assertGreaterThan(0.0, (float) $invoice->cgst_amount, 'Intra-state must charge CGST.');
            $this->assertGreaterThan(0.0, (float) $invoice->sgst_amount, 'Intra-state must charge SGST.');
            $this->assertEqualsWithDelta(0.0, (float) $invoice->igst_amount, 0.001, 'Intra-state must not charge IGST.');

            return;
        }

        $this->assertGreaterThan(0.0, (float) $invoice->igst_amount, 'Inter-state must charge IGST.');
        $this->assertEqualsWithDelta(0.0, (float) $invoice->cgst_amount, 0.001, 'Inter-state must not charge CGST.');
        $this->assertEqualsWithDelta(0.0, (float) $invoice->sgst_amount, 0.001, 'Inter-state must not charge SGST.');
    }
}
