<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Invoice;
use App\Services\Billing\InvoiceSettlementPlanner;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Tests\TestCase;

/**
 * The planner is pure: given the edited total and the money already recorded,
 * it decides the settled state and how much allocation must be released.
 */
final class InvoiceSettlementPlannerTest extends TestCase
{
    public function test_no_payments_keeps_the_posted_status_and_the_full_outstanding(): void
    {
        $result = $this->plan(newTotal: 1000.00);

        $this->assertEqualsWithDelta(1000.0, $result['total'], 0.001);
        $this->assertSame(0.0, $result['paid_amount']);
        $this->assertEqualsWithDelta(1000.0, $result['outstanding'], 0.001);
        $this->assertSame(Invoice::STATUS_SENT, $result['status']);
        $this->assertNull($result['paid_at']);
        $this->assertSame(0.0, $result['release_allocations']);
        $this->assertSame(0.0, $result['customer_credit']);
        $this->assertSame(0.0, $result['excess']);
    }

    public function test_partial_payment_with_unchanged_total_releases_nothing(): void
    {
        $result = $this->plan(
            newTotal: 1000.00,
            paidAmount: 400.00,
            appliedAmount: 400.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PARTIAL,
        );

        $this->assertSame(Invoice::STATUS_PARTIAL, $result['status']);
        $this->assertEqualsWithDelta(400.0, $result['paid_amount'], 0.001);
        $this->assertEqualsWithDelta(600.0, $result['outstanding'], 0.001);
        $this->assertSame(0.0, $result['release_allocations']);
        $this->assertSame(0.0, $result['customer_credit']);
        $this->assertSame(0.0, $result['excess']);
    }

    public function test_total_increased_above_paid_keeps_the_invoice_partial(): void
    {
        $result = $this->plan(
            newTotal: 1500.00,
            paidAmount: 400.00,
            appliedAmount: 400.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PARTIAL,
        );

        $this->assertSame(Invoice::STATUS_PARTIAL, $result['status']);
        $this->assertEqualsWithDelta(400.0, $result['paid_amount'], 0.001);
        $this->assertEqualsWithDelta(1100.0, $result['outstanding'], 0.001);
        $this->assertSame(0.0, $result['release_allocations']);
        $this->assertSame(0.0, $result['customer_credit']);
        $this->assertSame(0.0, $result['excess']);
    }

    public function test_total_reduced_below_paid_releases_the_difference(): void
    {
        $result = $this->plan(
            newTotal: 500.00,
            paidAmount: 1000.00,
            appliedAmount: 1000.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
        );

        $this->assertSame(Invoice::STATUS_PAID, $result['status']);
        $this->assertEqualsWithDelta(500.0, $result['paid_amount'], 0.001);
        $this->assertEqualsWithDelta(0.0, $result['outstanding'], 0.001);
        $this->assertEqualsWithDelta(500.0, $result['release_allocations'], 0.001);
        $this->assertEqualsWithDelta(500.0, $result['customer_credit'], 0.001);
        $this->assertEqualsWithDelta(500.0, $result['excess'], 0.001);
        $this->assertNotNull($result['paid_at']);
    }

    public function test_fully_paid_invoice_with_a_reduced_total_stays_paid(): void
    {
        $result = $this->plan(
            newTotal: 700.00,
            paidAmount: 1000.00,
            appliedAmount: 1000.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
        );

        $this->assertSame(Invoice::STATUS_PAID, $result['status']);
        $this->assertEqualsWithDelta(700.0, $result['paid_amount'], 0.001);
        $this->assertEqualsWithDelta(300.0, $result['release_allocations'], 0.001);
        $this->assertEqualsWithDelta(300.0, $result['customer_credit'], 0.001);
    }

    public function test_clamped_overpayment_releases_the_allocated_excess(): void
    {
        $result = $this->plan(
            newTotal: 800.00,
            paidAmount: 1000.00,
            appliedAmount: 1000.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
        );

        $this->assertEqualsWithDelta(800.0, $result['paid_amount'], 0.001);
        $this->assertEqualsWithDelta(200.0, $result['release_allocations'], 0.001);
        $this->assertEqualsWithDelta(200.0, $result['customer_credit'], 0.001);
        $this->assertEqualsWithDelta(200.0, $result['excess'], 0.001);
    }

    public function test_drift_between_paid_amount_and_allocations_caps_the_release(): void
    {
        $result = $this->plan(
            newTotal: 500.00,
            paidAmount: 1000.00,
            appliedAmount: 600.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
        );

        // Only 600 was ever allocated, so only the 100 above the new total can
        // be released - never the 500 of nominal overpayment.
        $this->assertEqualsWithDelta(100.0, $result['release_allocations'], 0.001);
        $this->assertEqualsWithDelta(100.0, $result['customer_credit'], 0.001);
        $this->assertEqualsWithDelta(500.0, $result['excess'], 0.001);
    }

    public function test_paid_amount_without_allocations_releases_nothing(): void
    {
        $result = $this->plan(
            newTotal: 800.00,
            paidAmount: 1000.00,
            appliedAmount: 0.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
        );

        // A legacy paid_amount with no backing allocation never fabricates
        // customer credit.
        $this->assertSame(0.0, $result['release_allocations']);
        $this->assertSame(0.0, $result['customer_credit']);
        $this->assertEqualsWithDelta(200.0, $result['excess'], 0.001);
    }

    public function test_pending_payment_without_money_keeps_an_overdue_invoice_overdue(): void
    {
        $result = $this->plan(
            newTotal: 1000.00,
            paidAmount: 0.0,
            appliedAmount: 0.0,
            hasPayments: true,
            currentStatus: Invoice::STATUS_OVERDUE,
        );

        // A pending gateway row is not money: it must not reset the dunning
        // state an overdue invoice earned.
        $this->assertSame(Invoice::STATUS_OVERDUE, $result['status']);
    }

    public function test_pending_payment_without_money_downgrades_a_paid_invoice_to_sent(): void
    {
        $result = $this->plan(
            newTotal: 1000.00,
            paidAmount: 0.0,
            appliedAmount: 0.0,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
        );

        // A paid status nothing backs any more cannot stand; it falls back
        // to the ordinary due state instead.
        $this->assertSame(Invoice::STATUS_SENT, $result['status']);
    }

    public function test_zero_total_with_money_releases_the_applied_amount(): void
    {
        $result = $this->plan(
            newTotal: 0.0,
            paidAmount: 500.00,
            appliedAmount: 500.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PARTIAL,
        );

        $this->assertEqualsWithDelta(0.0, $result['total'], 0.001);
        $this->assertEqualsWithDelta(0.0, $result['paid_amount'], 0.001);
        $this->assertEqualsWithDelta(0.0, $result['outstanding'], 0.001);
        $this->assertSame(Invoice::STATUS_PAID, $result['status']);
        $this->assertEqualsWithDelta(500.0, $result['release_allocations'], 0.001);
        $this->assertEqualsWithDelta(500.0, $result['customer_credit'], 0.001);
    }

    public function test_existing_paid_at_is_preserved_while_the_invoice_stays_paid(): void
    {
        $paidAt = CarbonImmutable::parse('2026-01-15 10:30:00');

        $result = $this->plan(
            newTotal: 1000.00,
            paidAmount: 1000.00,
            appliedAmount: 1000.00,
            hasPayments: true,
            currentStatus: Invoice::STATUS_PAID,
            existingPaidAt: $paidAt,
            postedStatus: Invoice::STATUS_PAID,
        );

        $this->assertSame(Invoice::STATUS_PAID, $result['status']);
        $this->assertSame($paidAt, $result['paid_at']);
    }

    /**
     * @return array{total:float,paid_amount:float,outstanding:float,status:string,paid_at:CarbonInterface|null,release_allocations:float,customer_credit:float,excess:float}
     */
    private function plan(
        float $newTotal,
        float $paidAmount = 0.0,
        float $appliedAmount = 0.0,
        bool $hasPayments = false,
        string $currentStatus = Invoice::STATUS_SENT,
        ?CarbonInterface $existingPaidAt = null,
        string $postedStatus = Invoice::STATUS_SENT,
    ): array {
        return app(InvoiceSettlementPlanner::class)->plan(
            $newTotal,
            $paidAmount,
            $appliedAmount,
            $hasPayments,
            $currentStatus,
            $existingPaidAt,
            $postedStatus,
        );
    }
}
