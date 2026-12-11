<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\PeriodCorrectionRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\PeriodCorrectionRequestService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Period correction requests: an invoice frozen by a locked or closed period
 * can only be corrected through a reason-carrying request; an authorized
 * decision approves it (re-opening the period through the audited
 * transitions) or rejects it, and cancellation is the requester's or an
 * administrator's.
 */
final class PeriodCorrectionRequestTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PeriodCorrectionRequestService
    {
        return app(PeriodCorrectionRequestService::class);
    }

    /**
     * A panel user holding exactly the given permissions on a role.
     *
     * Each caller gets its own role name when it asks for one, so two users
     * with different permission sets can coexist in one test without
     * resyncing the same role under each other.
     *
     * @param  array<int, string>  $permissions
     */
    private function userWithPermissions(array $permissions, string $roleName = 'admin'): User
    {
        $user = User::factory()->create();

        $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);

        $role->permissions()->sync(
            Permission::whereIn('name', $permissions)->pluck('id')->all(),
        );

        $user->assignRole($roleName);

        return $user;
    }

    /**
     * A user with no panel role: no granular permissions and not an admin.
     */
    private function plainUser(): User
    {
        return User::factory()->create();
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
    private function invoice(int $customerId, array $overrides = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-2627-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'amount' => 100.0,
            'tax' => 0,
            'total' => 100.0,
            'status' => Invoice::STATUS_SENT,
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

    private function period(
        string $name = 'FY 2026-27',
        string $start = '2026-04-01',
        string $end = '2027-03-31',
        string $status = FinancialPeriod::STATUS_OPEN,
    ): FinancialPeriod {
        return FinancialPeriod::create([
            'name' => $name,
            'start_date' => $start,
            'end_date' => $end,
            'status' => $status,
        ]);
    }

    private function assertValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected a ValidationException on '{$key}'.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function assertAuthorizationDenied(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected an AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    // ─── Requesting ──────────────────────────────────────────────

    public function test_a_request_on_an_invoice_in_a_locked_period_is_created_pending_with_its_reason_and_audit(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $requester = $this->plainUser();

        $correction = $this->service()->request($invoice, '  The amount is wrong  ', $requester);

        $this->assertTrue($correction->isPending());
        $this->assertSame('The amount is wrong', $correction->reason);
        $this->assertSame($invoice->id, (int) $correction->invoice_id);
        $this->assertSame($period->id, (int) $correction->financial_period_id);
        $this->assertSame($requester->id, (int) $correction->requested_by);

        $log = ActivityLog::query()->where('action', 'period_correction.requested')->sole();

        $this->assertSame($invoice->id, $log->metadata['invoice_id']);
        $this->assertSame($period->name, $log->metadata['period']);
        $this->assertSame('The amount is wrong', $log->metadata['reason']);
        $this->assertSame($requester->id, $log->user_id);
    }

    public function test_a_request_on_an_open_period_invoice_is_rejected(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $this->period();

        $this->assertValidationError('period', fn () => $this->service()->request($invoice, 'Wrong amount', $this->plainUser()));

        $this->assertSame(0, PeriodCorrectionRequest::count());
    }

    public function test_a_second_pending_request_for_the_same_invoice_is_rejected(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $requester = $this->plainUser();

        $this->service()->request($invoice, 'First reason', $requester);

        $this->assertValidationError('invoice', fn () => $this->service()->request($invoice, 'Second reason', $requester));

        $this->assertSame(1, PeriodCorrectionRequest::count());
    }

    // ─── Approving ───────────────────────────────────────────────

    public function test_approve_without_the_reopen_permission_is_forbidden_and_changes_nothing(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $correction = $this->service()->request($invoice, 'Wrong amount', $this->plainUser());
        $decider = $this->userWithPermissions(['accounting.adjust']);

        $this->assertAuthorizationDenied(fn () => $this->service()->approve($correction, $decider));

        $this->assertTrue($correction->fresh()->isPending());
        $this->assertNull($correction->fresh()->decided_at);
        $this->assertTrue($period->fresh()->isLocked());
        $this->assertFalse(ActivityLog::query()->where('action', 'period_correction.approved')->exists());
    }

    public function test_approve_sets_approved_and_unlocks_a_locked_period(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $correction = $this->service()->request($invoice, 'Wrong amount', $this->plainUser());
        $decider = $this->userWithPermissions(['accounting.reopen_period']);

        $approved = $this->service()->approve($correction, $decider, 'Verified with the customer');

        $this->assertTrue($approved->isApproved());
        $this->assertSame($decider->id, (int) $approved->decided_by);
        $this->assertNotNull($approved->decided_at);
        $this->assertSame('Verified with the customer', $approved->decision_reason);

        $period->refresh();
        $this->assertTrue($period->isOpen());
        $this->assertNull($period->locked_at);

        $log = ActivityLog::query()->where('action', 'period_correction.approved')->sole();
        $this->assertSame($invoice->id, $log->metadata['invoice_id']);
        $this->assertSame($decider->id, $log->user_id);
    }

    public function test_approve_on_a_closed_period_reopens_it_to_open(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_CLOSED);

        $correction = $this->service()->request($invoice, 'Filed value is wrong', $this->plainUser());
        $decider = $this->userWithPermissions(['accounting.reopen_period']);

        $this->service()->approve($correction, $decider);

        $period->refresh();
        $this->assertTrue($period->isOpen());
        $this->assertNull($period->locked_at);
        $this->assertNull($period->closed_at);

        // The controlled path is recorded step by step: closed -> locked -> open.
        $this->assertTrue(ActivityLog::query()->where('action', 'financial_period.reopened')->exists());
        $this->assertTrue(ActivityLog::query()->where('action', 'financial_period.unlocked')->exists());
    }

    // ─── Rejecting and cancelling ────────────────────────────────

    public function test_reject_sets_rejected_and_leaves_the_period_unchanged(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $correction = $this->service()->request($invoice, 'Wrong amount', $this->plainUser());
        $decider = $this->userWithPermissions(['accounting.adjust']);

        $rejected = $this->service()->reject($correction, $decider, 'The invoice is correct');

        $this->assertTrue($rejected->isRejected());
        $this->assertSame('The invoice is correct', $rejected->decision_reason);
        $this->assertSame($decider->id, (int) $rejected->decided_by);
        $this->assertTrue($period->fresh()->isLocked());
        $this->assertTrue(ActivityLog::query()->where('action', 'period_correction.rejected')->exists());
    }

    public function test_cancel_is_allowed_for_the_requester_but_not_for_another_non_admin(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $requester = $this->plainUser();
        $correction = $this->service()->request($invoice, 'Wrong amount', $requester);

        $this->assertAuthorizationDenied(fn () => $this->service()->cancel($correction, $this->plainUser()));

        $this->assertTrue($correction->fresh()->isPending());

        $cancelled = $this->service()->cancel($correction->fresh(), $requester);

        $this->assertTrue($cancelled->isCancelled());
        $this->assertTrue(ActivityLog::query()->where('action', 'period_correction.cancelled')->exists());
    }

    // ─── Integration with the invoice edit guard ─────────────────

    public function test_after_approval_an_invoice_edit_the_period_guard_blocked_now_passes(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $editor = $this->userWithPermissions(['invoices.view', 'invoices.edit']);

        $this->actingAs($editor);

        $payload = $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Corrected', 'quantity' => 2, 'unit_price' => 50.0],
            ],
        ]);

        // The locked period blocks the financial edit before any approval.
        $this->put(route('admin.invoices.update', $invoice), $payload)->assertSessionHasErrors('period');

        $this->assertSame('Hosting', $invoice->fresh()->items()->sole()->description);

        $correction = $this->service()->request($invoice, 'Amount corrected after review', $editor);
        $decider = $this->userWithPermissions(['accounting.reopen_period'], 'accountant');

        $this->service()->approve($correction, $decider);

        $this->assertTrue($period->fresh()->isOpen());

        $this->put(route('admin.invoices.update', $invoice), $payload)->assertRedirect();

        $this->assertSame('Corrected', $invoice->fresh()->items()->sole()->description);
    }
}
