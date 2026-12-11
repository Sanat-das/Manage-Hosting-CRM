<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BillingAdjustment;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Cancelling a credit or debit note that has not moved money (billing slice 9c).
 *
 * A draft or issued note closes as cancelled with its reason recorded; an
 * applied note has already moved money, stays immutable, and is corrected
 * with an opposite note instead.
 */
final class BillingAdjustmentCancelTest extends TestCase
{
    use RefreshDatabase;

    private BillingAdjustmentService $adjustments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adjustments = app(BillingAdjustmentService::class);
    }

    public function test_cancelling_a_draft_note_records_the_reason_and_time(): void
    {
        $invoice = $this->invoice($this->customer());
        $note = $this->draftNote($invoice);
        $actor = User::factory()->create();

        $cancelled = $this->adjustments->cancel($note, '  Raised in error  ', $actor->id);

        $this->assertSame(BillingAdjustment::STATUS_CANCELLED, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame('Raised in error', $cancelled->cancellation_reason);
        $this->assertNull($cancelled->adjustment_no);

        $this->assertDatabaseHas('billing_adjustments', [
            'id' => $note->id,
            'status' => 'cancelled',
            'cancellation_reason' => 'Raised in error',
        ]);

        $log = ActivityLog::query()->where('action', 'billing_adjustment.cancelled')->sole();

        $this->assertSame($note->id, (int) $log->subject_id);
        $this->assertSame($actor->id, (int) $log->user_id);
        $this->assertSame($note->type, $log->metadata['type']);
        $this->assertSame('Raised in error', $log->metadata['reason']);
        $this->assertSame($actor->id, (int) $log->metadata['actor']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function noteTypes(): array
    {
        return [
            'credit note' => [BillingAdjustment::TYPE_CREDIT, 'CN-'],
            'debit note' => [BillingAdjustment::TYPE_DEBIT, 'DN-'],
        ];
    }

    #[DataProvider('noteTypes')]
    public function test_cancelling_an_issued_note_keeps_its_document_number(string $type, string $prefix): void
    {
        $invoice = $this->invoice($this->customer());
        $issued = $this->adjustments->issue($this->draftNote($invoice, 300, $type));

        $this->assertStringStartsWith($prefix, (string) $issued->adjustment_no);

        $cancelled = $this->adjustments->cancel($issued, 'Customer disputed the amount');

        $this->assertSame(BillingAdjustment::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame($issued->adjustment_no, $cancelled->adjustment_no);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame('Customer disputed the amount', $cancelled->cancellation_reason);
    }

    public function test_an_applied_note_cannot_be_cancelled_and_nothing_changes(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 1000);
        $applied = $this->adjustments->applyCreditNote(
            $this->adjustments->issue($this->draftNote($invoice, 300)),
        );

        $before = [
            'status' => $applied->status,
            'paid_amount' => (float) $invoice->fresh()->paid_amount,
            'wallet' => CustomerWallet::count(),
            'journal' => JournalEntry::count(),
        ];

        $this->assertSame(BillingAdjustment::STATUS_APPLIED, $before['status']);
        $this->assertGreaterThan(0, $before['wallet']);
        $this->assertGreaterThan(0, $before['journal']);

        $this->assertValidationError('status', fn () => $this->adjustments->cancel($applied->fresh(), 'No longer needed'));

        $fresh = $applied->fresh();

        $this->assertSame($before['status'], $fresh->status);
        $this->assertNull($fresh->cancelled_at);
        $this->assertNull($fresh->cancellation_reason);
        $this->assertSame($before['paid_amount'], (float) $invoice->fresh()->paid_amount);
        $this->assertSame($before['wallet'], CustomerWallet::count());
        $this->assertSame($before['journal'], JournalEntry::count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'billing_adjustment.cancelled')->count());
    }

    public function test_cancelling_twice_is_rejected(): void
    {
        $invoice = $this->invoice($this->customer());
        $cancelled = $this->adjustments->cancel($this->draftNote($invoice), 'First reason');

        $this->assertValidationError('status', fn () => $this->adjustments->cancel($cancelled->fresh(), 'Second reason'));

        $fresh = $cancelled->fresh();

        $this->assertSame(BillingAdjustment::STATUS_CANCELLED, $fresh->status);
        $this->assertSame('First reason', $fresh->cancellation_reason);
    }

    public function test_a_blank_reason_is_rejected(): void
    {
        $invoice = $this->invoice($this->customer());
        $note = $this->draftNote($invoice);

        $this->assertValidationError('reason', fn () => $this->adjustments->cancel($note, '   '));

        $fresh = $note->fresh();

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $fresh->status);
        $this->assertNull($fresh->cancelled_at);
        $this->assertNull($fresh->cancellation_reason);
    }

    public function test_the_http_cancel_requires_a_reason(): void
    {
        $invoice = $this->invoice($this->customer());
        $note = $this->draftNote($invoice);

        $this->actingAs($this->admin())
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.adjustments.cancel', [$invoice, $note]), [])
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHasErrors('reason');

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->fresh()->status);
    }

    public function test_the_http_cancel_marks_the_note_cancelled(): void
    {
        $invoice = $this->invoice($this->customer());
        $note = $this->draftNote($invoice);

        $this->actingAs($this->admin())
            ->from(route('admin.invoices.show', $invoice))
            ->post(route('admin.invoices.adjustments.cancel', [$invoice, $note]), ['reason' => 'Duplicate note'])
            ->assertRedirect(route('admin.invoices.show', $invoice))
            ->assertSessionHas('success', 'Note cancelled.');

        $fresh = $note->fresh();

        $this->assertSame(BillingAdjustment::STATUS_CANCELLED, $fresh->status);
        $this->assertSame('Duplicate note', $fresh->cancellation_reason);
    }

    public function test_a_note_from_another_invoice_returns_not_found(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer);
        $otherInvoice = $this->invoice($customer);
        $note = $this->draftNote($otherInvoice);

        $this->actingAs($this->admin())
            ->post(route('admin.invoices.adjustments.cancel', [$invoice, $note]), ['reason' => 'Wrong invoice'])
            ->assertNotFound();

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->fresh()->status);
    }

    public function test_a_user_without_the_note_permission_is_forbidden(): void
    {
        $invoice = $this->invoice($this->customer());
        $note = $this->draftNote($invoice);

        // The editor role can reach the panel and is given invoices.edit, but
        // carries neither invoice.credit_note nor invoice.debit_note.
        $editor = Role::query()->where('name', 'editor')->firstOrFail();
        $editor->permissions()->syncWithoutDetaching([
            Permission::firstOrCreate(['name' => 'invoices.edit'], ['label' => 'Edit Invoices'])->id,
        ]);

        $user = User::factory()->create();
        $user->assignRole('editor');

        $this->assertTrue($user->hasPermission('invoices.edit'));
        $this->assertFalse($user->hasPermission('invoice.credit_note'));

        $this->actingAs($user)
            ->post(route('admin.invoices.adjustments.cancel', [$invoice, $note]), ['reason' => 'No authority'])
            ->assertForbidden();

        $this->assertSame(BillingAdjustment::STATUS_DRAFT, $note->fresh()->status);
    }

    public function test_the_adjustments_tab_shows_cancel_only_for_draft_and_issued_notes(): void
    {
        $invoice = $this->invoice($this->customer());
        $draft = $this->draftNote($invoice);
        $issued = $this->adjustments->issue($this->draftNote($invoice));
        $applied = $this->adjustments->applyCreditNote($this->adjustments->issue($this->draftNote($invoice, 100)));
        $cancelled = $this->adjustments->cancel($this->draftNote($invoice), 'No longer needed');

        $response = $this->actingAs($this->admin())->get(route('admin.invoices.show', $invoice));

        $response->assertOk();
        $response->assertSee(route('admin.invoices.adjustments.cancel', [$invoice, $draft]), false);
        $response->assertSee(route('admin.invoices.adjustments.cancel', [$invoice, $issued]), false);
        $response->assertDontSee(route('admin.invoices.adjustments.cancel', [$invoice, $applied]), false);
        $response->assertDontSee(route('admin.invoices.adjustments.cancel', [$invoice, $cancelled]), false);
        $response->assertSeeText('No longer needed');
    }

    // ─────────────────────────────── helpers ───────────────────────────────

    private function admin(): User
    {
        $user = User::factory()->create();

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
    private function invoice(Customer $customer, float $total = 1000, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-CANCEL-'.random_int(10000, 99999),
            'amount' => $total,
            'tax' => 0,
            'total' => $total,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ], $overrides));
    }

    private function draftNote(Invoice $invoice, float $amount = 300, string $type = BillingAdjustment::TYPE_CREDIT): BillingAdjustment
    {
        return $this->adjustments->create($invoice, $type, [
            'adjustment_date' => '2026-05-10',
        ], [
            ['description' => 'Service credit', 'quantity' => 1, 'unit_price' => $amount],
        ]);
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
