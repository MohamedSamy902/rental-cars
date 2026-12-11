<?php

namespace Tests\Unit;

use App\Services\Accounting\MonthSettlement;
use PHPUnit\Framework\TestCase;

class MonthSettlementTest extends TestCase
{
    public function test_allocate_settles_prior_months_fifo_then_draw_current(): void
    {
        $chunks = MonthSettlement::allocate(
            15000,
            ['2026-10' => 10000, '2026-11' => 10000],
            '2026-12',
        );

        $this->assertSame([
            ['for_month' => '2026-10', 'amount' => 10000, 'kind' => 'settlement'],
            ['for_month' => '2026-11', 'amount' => 5000, 'kind' => 'settlement'],
        ], $chunks);
    }

    public function test_allocate_excess_goes_to_current_month(): void
    {
        $chunks = MonthSettlement::allocate(
            15000,
            ['2026-11' => 10000],
            '2026-12',
        );

        $this->assertSame([
            ['for_month' => '2026-11', 'amount' => 10000, 'kind' => 'settlement'],
            ['for_month' => '2026-12', 'amount' => 5000, 'kind' => 'draw'],
        ], $chunks);
    }

    public function test_partial_leaves_later_months_untouched(): void
    {
        $chunks = MonthSettlement::allocate(
            6000,
            ['2026-11' => 10000],
            '2026-12',
        );

        $this->assertSame([
            ['for_month' => '2026-11', 'amount' => 6000, 'kind' => 'settlement'],
        ], $chunks);
    }

    public function test_month_end_date(): void
    {
        $this->assertSame('2026-11-30', MonthSettlement::monthEndDate('2026-11'));
        $this->assertSame('2026-02-28', MonthSettlement::monthEndDate('2026-02'));
    }
}
