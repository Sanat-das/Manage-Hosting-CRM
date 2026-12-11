<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\PeriodCorrectionRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The correction-request UI: filing a request from a frozen invoice, deciding
 * it from the financial-periods queue, and the permission gates on each action.
 */
final class PeriodCorrectionRequestUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A panel user holding exactly the given permissions on a role.
     *
     * The role name must be one the admin middleware admits (viewer, staff,
     * ...). Two users with different permission sets need distinct names:
     * syncing the same role twice would change the first user's access.
     *
     * @param  array<int, string>  $permissions
     */
    private function userWithPermissions(array $permissions, string $roleName = 'staff'): User
    {
        $user = User::factory()->create();

        $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);

        $role->permissions()->sync(
            Permission::whereIn('name', $permissions)->pluck('id')->all(),
        );

        $user->assignRole($roleName);

        return $user;
    }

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

    private function pendingRequest(Invoice $invoice, FinancialPeriod $period, ?User $requester = null): PeriodCorrectionRequest
    {
        return PeriodCorrectionRequest::create([
            'invoice_id' => $invoice->id,
            'financial_period_id' => $period->id,
            'requested_by' => ($requester ?? $this->plainUser())->id,
            'reason' => 'The amount is wrong',
            'status' => PeriodCorrectionRequest::STATUS_PENDING,
        ]);
    }

    // ─── Filing a request ───────────────────────────────────────

    public function test_a_correction_request_can_be_filed_for_an_invoice_in_a_locked_period(): void
    {
        $actor = $this->userWithPermissions(['invoices.view', 'invoices.edit']);
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $this->actingAs($actor)
            ->post(route('admin.invoices.correction-requests.store', $invoice), ['reason' => 'The tax amount is wrong'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('period_correction_requests', [
            'invoice_id' => $invoice->id,
            'financial_period_id' => $period->id,
            'requested_by' => $actor->id,
            'reason' => 'The tax amount is wrong',
            'status' => PeriodCorrectionRequest::STATUS_PENDING,
        ]);
    }

    public function test_filing_for_an_invoice_in_an_open_period_is_rejected(): void
    {
        $actor = $this->userWithPermissions(['invoices.view', 'invoices.edit']);
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $this->period();

        $this->actingAs($actor)
            ->post(route('admin.invoices.correction-requests.store', $invoice), ['reason' => 'The amount is wrong'])
            ->assertSessionHasErrors('period');

        $this->assertSame(0, PeriodCorrectionRequest::count());
    }

    // ─── Deciding ───────────────────────────────────────────────

    public function test_approve_with_the_reopen_permission_reopens_the_period_and_marks_the_request_approved(): void
    {
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $correction = $this->pendingRequest($invoice, $period);

        $decider = $this->userWithPermissions(['accounting.reopen_period']);

        $this->actingAs($decider)
            ->post(route('admin.period-correction-requests.approve', $correction), ['decision_reason' => 'Verified with the customer'])
            ->assertRedirect(route('admin.financial-periods.index'))
            ->assertSessionHas('success');

        $correction->refresh();
        $this->assertTrue($correction->isApproved());
        $this->assertSame($decider->id, (int) $correction->decided_by);
        $this->assertSame('Verified with the customer', $correction->decision_reason);
        $this->assertTrue($period->fresh()->isOpen());
    }

    public function test_approve_without_the_reopen_permission_is_forbidden_and_changes_nothing(): void
    {
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $correction = $this->pendingRequest($invoice, $period);

        $actor = $this->userWithPermissions(['invoices.view']);

        $this->actingAs($actor)
            ->post(route('admin.period-correction-requests.approve', $correction))
            ->assertForbidden();

        $this->assertTrue($correction->fresh()->isPending());
        $this->assertTrue($period->fresh()->isLocked());
    }

    public function test_reject_with_the_adjust_permission_marks_the_request_rejected_and_leaves_the_period_locked(): void
    {
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $correction = $this->pendingRequest($invoice, $period);

        $decider = $this->userWithPermissions(['accounting.adjust']);

        $this->actingAs($decider)
            ->post(route('admin.period-correction-requests.reject', $correction), ['decision_reason' => 'The invoice is correct'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $correction->refresh();
        $this->assertTrue($correction->isRejected());
        $this->assertSame('The invoice is correct', $correction->decision_reason);
        $this->assertTrue($period->fresh()->isLocked());
    }

    public function test_the_requester_can_cancel_their_pending_request(): void
    {
        $requester = $this->userWithPermissions(['invoices.edit']);
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $correction = $this->pendingRequest($invoice, $period, $requester);

        $this->actingAs($requester)
            ->post(route('admin.period-correction-requests.cancel', $correction))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($correction->fresh()->isCancelled());
        $this->assertTrue($period->fresh()->isLocked());
    }

    // ─── Rendered pages ────────────────────────────────────────

    public function test_the_financial_periods_page_lists_the_pending_request_with_its_action_buttons(): void
    {
        $requester = $this->plainUser();
        $invoice = $this->invoice($this->customer()->id, ['invoice_date' => '2026-05-10']);
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);
        $correction = $this->pendingRequest($invoice, $period, $requester);

        $viewer = $this->userWithPermissions([
            'invoices.view',
            'invoices.edit',
            'accounting.reopen_period',
            'accounting.adjust',
        ]);

        $response = $this->actingAs($viewer)->get(route('admin.financial-periods.index'));

        $response->assertOk();
        $response->assertSeeText('Pending correction requests');
        $response->assertSeeText($invoice->invoice_no);
        $response->assertSeeText($period->name);
        $response->assertSeeText($requester->full_name);
        $response->assertSeeText('The amount is wrong');
        $response->assertSee(route('admin.invoices.show', $invoice), false);
        $response->assertSee(route('admin.period-correction-requests.approve', $correction), false);
        $response->assertSee(route('admin.period-correction-requests.reject', $correction), false);
        $response->assertSee(route('admin.period-correction-requests.cancel', $correction), false);
    }

    public function test_the_financial_periods_page_shows_an_empty_state_without_pending_requests(): void
    {
        $viewer = $this->userWithPermissions(['invoices.view']);

        $this->actingAs($viewer)
            ->get(route('admin.financial-periods.index'))
            ->assertOk()
            ->assertSeeText('No pending correction requests');
    }

    public function test_the_invoice_show_page_renders_the_correction_form_only_for_a_locked_period(): void
    {
        $actor = $this->userWithPermissions(['invoices.view', 'invoices.edit']);
        $customer = $this->customer();

        $this->period('Q1 FY 2026-27', '2026-04-01', '2026-06-30', FinancialPeriod::STATUS_LOCKED);
        $this->period('Q2 FY 2026-27', '2026-07-01', '2026-09-30');

        $lockedInvoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);

        $this->actingAs($actor)
            ->get(route('admin.invoices.show', $lockedInvoice))
            ->assertOk()
            ->assertSeeText('Request period correction')
            ->assertSee(route('admin.invoices.correction-requests.store', $lockedInvoice), false);

        $openInvoice = $this->invoice($customer->id, ['invoice_date' => '2026-08-15']);

        $this->actingAs($actor)
            ->get(route('admin.invoices.show', $openInvoice))
            ->assertOk()
            ->assertDontSeeText('Request period correction')
            ->assertDontSee(route('admin.invoices.correction-requests.store', $openInvoice), false);
    }
}
