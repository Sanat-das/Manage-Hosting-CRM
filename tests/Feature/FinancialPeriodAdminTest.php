<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\JournalPostingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The financial-period admin screen: the list with status and trial balance,
 * creating a financial year, and the permission-gated lifecycle transitions
 * with their reasons.
 */
final class FinancialPeriodAdminTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A panel user holding exactly the given permissions on the admin role.
     *
     * The shared TestCase seeds the admin role with the whole catalog, so the
     * role is reset to the requested set to keep each gate exact.
     *
     * @param  array<int, string>  $permissions
     */
    private function actingAsAdmin(array $permissions): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        $adminRole->permissions()->sync(
            Permission::whereIn('name', $permissions)->pluck('id')->all(),
        );

        $user->assignRole('admin');

        return $this->actingAs($user);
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
        return Invoice::create(array_merge([
            'customer_id' => $customerId,
            'invoice_no' => 'INV-2627-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'amount' => 100.0,
            'tax' => 0,
            'total' => 100.0,
            'status' => Invoice::STATUS_SENT,
            'due_date' => now()->addDays(7),
        ], $overrides));
    }

    // ─── Index ───────────────────────────────────────────────────

    public function test_index_renders_a_period_with_its_status_and_balanced_badge(): void
    {
        $period = $this->period('FY 2026-27', '2026-04-01', '2027-03-31', FinancialPeriod::STATUS_LOCKED);
        $customer = $this->customer();

        // One dated invoice and one undated (counted by created_at).
        $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $this->invoice($customer->id);

        $response = $this->actingAsAdmin(['invoices.view'])->get(route('admin.financial-periods.index'));

        $response->assertOk();
        $response->assertSeeText('Financial Periods');
        $response->assertSeeText($period->name);
        $response->assertSeeText('Locked');
        $response->assertSeeText('Balanced');
        $response->assertSee('<td class="text-end grid-numeric">2</td>', false);
    }

    public function test_the_add_year_form_is_gated_by_the_close_period_permission(): void
    {
        // The admin role passes every gate through the package's Gate::before,
        // so the @can gate is observed on a non-admin panel role.
        $user = User::factory()->create();

        $viewer = Role::firstOrCreate(['name' => 'viewer'], ['label' => 'Viewer']);
        $viewer->permissions()->sync(
            Permission::whereIn('name', ['invoices.view'])->pluck('id')->all(),
        );

        $user->assignRole('viewer');

        $this->actingAs($user)
            ->get(route('admin.financial-periods.index'))
            ->assertOk()
            ->assertDontSee('name="year"', false);
    }

    public function test_a_user_without_the_invoices_view_permission_is_forbidden(): void
    {
        $this->actingAsAdmin(['invoices.create'])
            ->get(route('admin.financial-periods.index'))
            ->assertForbidden();
    }

    // ─── Create ─────────────────────────────────────────────────

    public function test_store_creates_the_financial_year_period_and_is_idempotent(): void
    {
        $this->actingAsAdmin(['invoices.view'])
            ->post(route('admin.financial-periods.store'), ['year' => 2026])
            ->assertForbidden();

        $this->actingAsAdmin(['invoices.view', 'accounting.close_period'])
            ->post(route('admin.financial-periods.store'), ['year' => 2026])
            ->assertRedirect(route('admin.financial-periods.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('financial_periods', [
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01 00:00:00',
            'end_date' => '2027-03-31 00:00:00',
            'status' => FinancialPeriod::STATUS_OPEN,
        ]);

        // A second post for the same year resolves to the same row.
        $this->post(route('admin.financial-periods.store'), ['year' => 2026])
            ->assertRedirect(route('admin.financial-periods.index'));

        $this->assertSame(1, FinancialPeriod::count());
    }

    // ─── Transitions ────────────────────────────────────────────

    public function test_lock_is_forbidden_without_the_close_permission_and_records_the_reason_when_allowed(): void
    {
        $period = $this->period();

        $this->actingAsAdmin(['invoices.view'])
            ->post(route('admin.financial-periods.lock', $period), ['reason' => 'Year-end audit'])
            ->assertForbidden();

        $this->assertTrue($period->fresh()->isOpen());

        $this->actingAsAdmin(['invoices.view', 'accounting.close_period'])
            ->post(route('admin.financial-periods.lock', $period), ['reason' => 'Year-end audit'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($period->fresh()->isLocked());

        $log = ActivityLog::query()->where('action', 'financial_period.locked')->sole();

        $this->assertSame('Year-end audit', $log->metadata['reason']);
        $this->assertSame($period->name, $log->metadata['period']);
    }

    public function test_unlock_requires_the_reopen_permission(): void
    {
        $period = $this->period(status: FinancialPeriod::STATUS_LOCKED);

        $this->actingAsAdmin(['invoices.view', 'accounting.close_period'])
            ->post(route('admin.financial-periods.unlock', $period))
            ->assertForbidden();

        $this->assertTrue($period->fresh()->isLocked());

        $this->actingAsAdmin(['invoices.view', 'accounting.reopen_period'])
            ->post(route('admin.financial-periods.unlock', $period), ['reason' => 'Late correction'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($period->fresh()->isOpen());
    }

    public function test_close_then_reopen_follow_the_state_machine_and_invalid_transitions_flash_an_error(): void
    {
        $period = $this->period();

        // Closing an open period is a domain rejection, not a 500.
        $this->actingAsAdmin(['invoices.view', 'accounting.close_period'])
            ->post(route('admin.financial-periods.close', $period))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertTrue($period->fresh()->isOpen());

        $this->post(route('admin.financial-periods.lock', $period))
            ->assertSessionHas('success');
        $this->post(route('admin.financial-periods.close', $period), ['reason' => 'Filed'])
            ->assertSessionHas('success');

        $this->assertTrue($period->fresh()->isClosed());
        $this->assertNotNull($period->fresh()->closed_at);

        $this->actingAsAdmin(['invoices.view', 'accounting.reopen_period'])
            ->post(route('admin.financial-periods.reopen', $period), ['reason' => 'Amendment'])
            ->assertSessionHas('success');

        // Reopen is a controlled correction: closed returns to locked.
        $this->assertTrue($period->fresh()->isLocked());
        $this->assertNull($period->fresh()->closed_at);
    }

    // ─── Trial balance ─────────────────────────────────────────

    public function test_trial_balance_reports_period_totals_and_carries_the_opening_balance(): void
    {
        $journal = app(JournalPostingService::class);
        $customer = $this->customer();

        $journal->post('opening_entry', $customer, Carbon::parse('2026-03-15'), [
            ['account' => '1100', 'debit' => 500, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 500],
        ]);

        $journal->post('period_entry', $customer, Carbon::parse('2026-05-10'), [
            ['account' => '1100', 'debit' => 100, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 100],
        ]);

        // Outside the range on the late side: must not leak into period or closing.
        $journal->post('next_year_entry', $customer, Carbon::parse('2027-04-01'), [
            ['account' => '1100', 'debit' => 50, 'credit' => 0],
            ['account' => '4000', 'debit' => 0, 'credit' => 50],
        ]);

        $balance = $journal->trialBalanceBetween(Carbon::parse('2026-04-01'), Carbon::parse('2027-03-31'));

        $this->assertEqualsWithDelta(500.0, $balance['opening_debit'], 0.001);
        $this->assertEqualsWithDelta(500.0, $balance['opening_credit'], 0.001);
        $this->assertEqualsWithDelta(100.0, $balance['period_debit'], 0.001);
        $this->assertEqualsWithDelta(100.0, $balance['period_credit'], 0.001);
        $this->assertEqualsWithDelta(600.0, $balance['closing_debit'], 0.001);
        $this->assertEqualsWithDelta(600.0, $balance['closing_credit'], 0.001);
        $this->assertTrue($balance['balanced']);

        // A one-sided line (data corruption, not a posting path) flips balanced.
        $rogue = JournalEntry::create([
            'entry_no' => 'JE-TEST-0001',
            'entry_date' => '2026-06-01',
            'event' => 'rogue_entry',
            'source_type' => $customer->getMorphClass(),
            'source_id' => $customer->id,
            'posted_at' => now(),
        ]);

        $rogue->lines()->create([
            'ledger_account_id' => LedgerAccount::query()->where('code', '1100')->sole()->id,
            'debit' => 25,
            'credit' => 0,
        ]);

        $unbalanced = $journal->trialBalanceBetween(Carbon::parse('2026-04-01'), Carbon::parse('2027-03-31'));

        $this->assertFalse($unbalanced['balanced']);
        $this->assertEqualsWithDelta(125.0, $unbalanced['period_debit'], 0.001);
        $this->assertEqualsWithDelta(100.0, $unbalanced['period_credit'], 0.001);
    }

    // ─── Rendered actions ─────────────────────────────────────

    public function test_action_buttons_match_each_period_status(): void
    {
        $open = $this->period('Open period', '2026-04-01', '2026-06-30');
        $locked = $this->period('Locked period', '2026-07-01', '2026-09-30', FinancialPeriod::STATUS_LOCKED);
        $closed = $this->period('Closed period', '2026-10-01', '2026-12-31', FinancialPeriod::STATUS_CLOSED);

        $response = $this->actingAsAdmin([
            'invoices.view',
            'accounting.close_period',
            'accounting.reopen_period',
        ])->get(route('admin.financial-periods.index'));

        $response->assertOk();

        // Open: lock only.
        $response->assertSee(route('admin.financial-periods.lock', $open), false);
        $response->assertDontSee(route('admin.financial-periods.unlock', $open), false);
        $response->assertDontSee(route('admin.financial-periods.close', $open), false);
        $response->assertDontSee(route('admin.financial-periods.reopen', $open), false);

        // Locked: close and unlock.
        $response->assertSee(route('admin.financial-periods.close', $locked), false);
        $response->assertSee(route('admin.financial-periods.unlock', $locked), false);
        $response->assertDontSee(route('admin.financial-periods.lock', $locked), false);
        $response->assertDontSee(route('admin.financial-periods.reopen', $locked), false);

        // Closed: reopen only.
        $response->assertSee(route('admin.financial-periods.reopen', $closed), false);
        $response->assertDontSee(route('admin.financial-periods.lock', $closed), false);
        $response->assertDontSee(route('admin.financial-periods.unlock', $closed), false);
        $response->assertDontSee(route('admin.financial-periods.close', $closed), false);
    }
}
