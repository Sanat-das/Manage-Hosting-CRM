<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\Invoice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\FinancialPeriodService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Financial periods: open periods allow billing edits, locked and closed ones
 * freeze them, and only accounting.reopen_period may pass the gate. The
 * lifecycle open -> locked -> closed (and its controlled reopen) is audited.
 */
final class FinancialPeriodTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsEditor(bool $canReopenPeriod = false): self
    {
        $user = User::factory()->create();

        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['label' => 'Administrator']);

        $permissions = ['invoices.view', 'invoices.create', 'invoices.edit'];

        if ($canReopenPeriod) {
            $permissions[] = 'accounting.reopen_period';
        }

        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
            $adminRole->permissions()->syncWithoutDetaching($permission->id);
        }

        // The seeded admin role holds every permission, reopen included.
        // Strip it unless this test grants it, so the period gate is real.
        if (! $canReopenPeriod) {
            $reopen = Permission::where('name', 'accounting.reopen_period')->first();

            if ($reopen !== null) {
                $adminRole->permissions()->detach($reopen->id);
            }
        }

        $user->assignRole('admin');

        return $this->actingAs($user);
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
        string $name,
        string $start,
        string $end,
        string $status = FinancialPeriod::STATUS_OPEN,
    ): FinancialPeriod {
        return FinancialPeriod::create([
            'name' => $name,
            'start_date' => $start,
            'end_date' => $end,
            'status' => $status,
        ]);
    }

    private function periodMessage(FinancialPeriod $period): string
    {
        return "The financial period {$period->name} is {$period->status}. Direct edits are blocked; an authorized adjustment is required.";
    }

    private function assertDomainRejection(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected a DomainException.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    // ─── Period resolution ────────────────────────────────────────

    public function test_ensure_for_date_creates_the_indian_financial_year_and_is_idempotent(): void
    {
        $periods = app(FinancialPeriodService::class);

        $april = $periods->ensureForDate('2026-04-01');

        $this->assertSame('FY 2026-27', $april->name);
        $this->assertSame('2026-04-01', $april->start_date->toDateString());
        $this->assertSame('2027-03-31', $april->end_date->toDateString());
        $this->assertTrue($april->isOpen());

        $this->assertTrue($periods->ensureForDate('2026-12-31')->is($april));
        $this->assertSame(1, FinancialPeriod::count());

        $march = $periods->ensureForDate('2026-03-31');

        $this->assertSame('FY 2025-26', $march->name);
        $this->assertSame('2025-04-01', $march->start_date->toDateString());
        $this->assertSame('2026-03-31', $march->end_date->toDateString());
        $this->assertSame(2, FinancialPeriod::count());
    }

    public function test_for_date_resolves_the_matching_period_among_several(): void
    {
        $periods = app(FinancialPeriodService::class);

        $previous = $periods->ensureForDate('2026-03-15');
        $current = $periods->ensureForDate('2026-04-15');

        $this->assertTrue($periods->forDate('2026-03-31')->is($previous));
        $this->assertTrue($periods->forDate('2026-04-01')->is($current));
        $this->assertNull($periods->forDate('2024-01-01'));

        // Overlapping rows resolve to the one that starts last.
        $inner = $this->period('May 2026', '2026-05-01', '2026-05-31');

        $this->assertTrue($periods->forDate('2026-05-15')->is($inner));
    }

    // ─── Invoice edit and create guards ───────────────────────────

    public function test_a_locked_period_blocks_an_item_edit_but_not_notes_or_remarks(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $locked = $this->period('FY 2026-27', '2026-04-01', '2027-03-31', FinancialPeriod::STATUS_LOCKED);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Rewritten', 'quantity' => 2, 'unit_price' => 50.0],
            ],
        ]))->assertSessionHasErrors(['period' => $this->periodMessage($locked)]);

        $this->assertSame('Hosting', $invoice->fresh()->items()->sole()->description);

        // The paper trail is not financial: it still saves.
        $paid = $this->invoice($customer->id, [
            'status' => Invoice::STATUS_PAID,
            'paid_amount' => 100.0,
            'paid_at' => now(),
            'invoice_date' => '2026-05-10',
        ]);

        $this->actingAsEditor()->put(route('admin.invoices.update', $paid), [
            'status' => 'paid',
            'notes' => 'Month-end note',
            'remarks' => 'Internal remark',
        ])->assertRedirect();

        $paid->refresh();
        $this->assertSame('Month-end note', $paid->notes);
        $this->assertSame('Internal remark', $paid->remarks);
    }

    public function test_a_user_with_reopen_period_permission_can_edit_the_same_locked_invoice(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $this->period('FY 2026-27', '2026-04-01', '2027-03-31', FinancialPeriod::STATUS_LOCKED);

        $payload = $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Corrected', 'quantity' => 2, 'unit_price' => 50.0],
            ],
        ]);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $payload)
            ->assertSessionHasErrors('period');

        $this->actingAsEditor(true)->put(route('admin.invoices.update', $invoice), $payload)
            ->assertRedirect();

        $this->assertSame('Corrected', $invoice->fresh()->items()->sole()->description);
    }

    public function test_moving_the_invoice_date_into_a_locked_period_is_rejected(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-08-15']);
        $this->period('Q2 FY 2026-27', '2026-07-01', '2026-09-30');
        $locked = $this->period('Q1 FY 2026-27', '2026-04-01', '2026-06-30', FinancialPeriod::STATUS_LOCKED);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'invoice_date' => '2026-05-10',
        ]))->assertSessionHasErrors(['period' => $this->periodMessage($locked)]);

        $this->assertSame('2026-08-15', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_moving_the_invoice_date_out_of_a_locked_period_is_rejected(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);
        $locked = $this->period('Q1 FY 2026-27', '2026-04-01', '2026-06-30', FinancialPeriod::STATUS_LOCKED);
        $this->period('Q2 FY 2026-27', '2026-07-01', '2026-09-30');

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'invoice_date' => '2026-08-15',
        ]))->assertSessionHasErrors(['period' => $this->periodMessage($locked)]);

        $this->assertSame('2026-05-10', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_creating_an_invoice_inside_a_locked_period_is_rejected(): void
    {
        $customer = $this->customer();
        $locked = $this->period('FY 2026-27', '2026-04-01', '2027-03-31', FinancialPeriod::STATUS_LOCKED);

        $this->actingAsEditor()->post(route('admin.invoices.store'), [
            'customer_id' => $customer->id,
            'status' => 'draft',
            'invoice_date' => '2026-05-10',
            'items' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ])->assertSessionHasErrors(['period' => $this->periodMessage($locked)]);

        $this->assertSame(0, Invoice::count());
    }

    public function test_no_period_row_means_editing_is_allowed(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer->id, ['invoice_date' => '2026-05-10']);

        $this->actingAsEditor()->put(route('admin.invoices.update', $invoice), $this->editPayload($invoice, [
            'items' => [
                ['id' => $invoice->items()->first()->id, 'description' => 'Updated', 'quantity' => 1, 'unit_price' => 100.0],
            ],
        ]))->assertRedirect();

        $this->assertSame('Updated', $invoice->fresh()->items()->sole()->description);
    }

    // ─── Lifecycle and audit ──────────────────────────────────────

    public function test_lock_unlock_close_and_reopen_transitions(): void
    {
        $periods = app(FinancialPeriodService::class);
        $actor = User::factory()->create();
        $period = $this->period('FY 2026-27', '2026-04-01', '2027-03-31');

        $periods->lock($period, $actor);
        $this->assertTrue($period->fresh()->isLocked());
        $this->assertNotNull($period->fresh()->locked_at);
        $this->assertSame($actor->id, (int) $period->fresh()->locked_by);

        $periods->unlock($period->fresh(), $actor);
        $this->assertTrue($period->fresh()->isOpen());
        $this->assertNull($period->fresh()->locked_at);
        $this->assertNull($period->fresh()->locked_by);

        $periods->lock($period->fresh(), $actor);
        $periods->close($period->fresh(), $actor);
        $this->assertTrue($period->fresh()->isClosed());
        $this->assertNotNull($period->fresh()->closed_at);

        // Reopening a closed period is a controlled correction: it returns to
        // locked, not open, so edits still need accounting.reopen_period.
        $periods->reopen($period->fresh(), $actor);
        $this->assertTrue($period->fresh()->isLocked());
        $this->assertNull($period->fresh()->closed_at);
    }

    public function test_transitions_reject_invalid_states(): void
    {
        $periods = app(FinancialPeriodService::class);

        $open = $this->period('Open period', '2026-04-01', '2026-06-30');
        $locked = $this->period('Locked period', '2026-07-01', '2026-09-30', FinancialPeriod::STATUS_LOCKED);
        $closed = $this->period('Closed period', '2026-10-01', '2026-12-31', FinancialPeriod::STATUS_CLOSED);

        $this->assertDomainRejection(fn () => $periods->unlock($open));
        $this->assertDomainRejection(fn () => $periods->close($open));
        $this->assertDomainRejection(fn () => $periods->reopen($open));

        $this->assertDomainRejection(fn () => $periods->lock($locked));
        $this->assertDomainRejection(fn () => $periods->reopen($locked));

        $this->assertDomainRejection(fn () => $periods->lock($closed));
        $this->assertDomainRejection(fn () => $periods->unlock($closed));
    }

    public function test_locking_a_period_writes_an_audit_activity(): void
    {
        $periods = app(FinancialPeriodService::class);
        $actor = User::factory()->create();
        $period = $this->period('FY 2026-27', '2026-04-01', '2027-03-31');

        $periods->lock($period, $actor);

        $log = ActivityLog::query()->where('action', 'financial_period.locked')->sole();

        $this->assertSame($period->name, $log->metadata['period']);
        $this->assertSame($actor->id, $log->metadata['actor']);
        $this->assertSame($actor->id, $log->user_id);
    }
}
