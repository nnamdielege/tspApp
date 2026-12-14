<?php

namespace Tests\Unit\Timesheets;

use App\Services\Timesheets\ContractorCostCalculator;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

class ContractorCostCalculatorTest extends TestCase
{
    use TimesheetFixtures;

    public static function cargoBearCases(): array
    {
        // worked minutes => [total billable minutes, ex GST, GST, inc GST]
        return [
            '0h worked' => [0, 360, 29100, 2910, 32010],
            '3h worked' => [180, 360, 29100, 2910, 32010],
            '4h worked' => [240, 360, 29100, 2910, 32010],
            '7h worked' => [420, 540, 43650, 4365, 48015],
            '4h07 rounds up to 4h15' => [247, 375, 30313, 3031, 33344],
        ];
    }

    #[DataProvider('cargoBearCases')]
    public function test_cargo_bear_travel_not_toward_minimum(int $worked, int $total, int $ex, int $gst, int $inc): void
    {
        $result = (new ContractorCostCalculator())->calculate($this->cargoBearCard(), $worked);

        $this->assertSame($total, $result->totalBillableMinutes);
        $this->assertSame(120, $result->travelMinutes);
        $this->assertSame($ex, $result->exGstCents);
        $this->assertSame($gst, $result->gstCents);
        $this->assertSame($inc, $result->incGstCents);
        $this->assertSame($result->exGstCents + $result->gstCents, $result->incGstCents);
    }

    public function test_minimum_applies_to_work_and_travel_is_added_on_top(): void
    {
        $r = (new ContractorCostCalculator())->calculate($this->cargoBearCard(), 180);

        $this->assertSame(180, $r->workedMinutes);
        $this->assertSame(240, $r->billableWorkMinutes);
        $this->assertTrue($r->minimumApplied);
        $this->assertSame(360, $r->totalBillableMinutes);
    }

    public function test_rounding_up_to_increment(): void
    {
        $r = (new ContractorCostCalculator())->calculate($this->cargoBearCard(), 247);

        $this->assertSame(247, $r->rawWorkedMinutes);
        $this->assertSame(255, $r->workedMinutes);
        $this->assertSame(255, $r->billableWorkMinutes);
        $this->assertFalse($r->minimumApplied);
    }

    public static function travelTowardMinimumCases(): array
    {
        return [
            '3h worked -> max(5h,4h)=5h' => [180, 300, 24250],
            '1h worked -> max(3h,4h)=4h' => [60, 240, 19400],
        ];
    }

    #[DataProvider('travelTowardMinimumCases')]
    public function test_travel_counts_toward_minimum(int $worked, int $total, int $ex): void
    {
        $card = $this->cargoBearCard(['travel_counts_toward_minimum' => true]);
        $r = (new ContractorCostCalculator())->calculate($card, $worked);

        $this->assertSame($total, $r->totalBillableMinutes);
        $this->assertSame($ex, $r->exGstCents);
        $this->assertSame($r->totalBillableMinutes, $r->billableWorkMinutes + $r->travelMinutes);
    }

    public function test_nearest_rounding(): void
    {
        $this->assertSame(240, ContractorCostCalculator::roundMinutes(247, 15, 'nearest'));
        $this->assertSame(255, ContractorCostCalculator::roundMinutes(248, 15, 'nearest'));
        $this->assertSame(250, ContractorCostCalculator::roundMinutes(245, 10, 'nearest')); // half rounds up
        $this->assertSame(250, ContractorCostCalculator::roundMinutes(247, 10, 'up'));
        $this->assertSame(247, ContractorCostCalculator::roundMinutes(247, 1, 'up'));
        $this->assertSame(0, ContractorCostCalculator::roundMinutes(0, 15, 'up'));
    }

    public function test_negative_worked_minutes_are_clamped_to_zero(): void
    {
        $r = (new ContractorCostCalculator())->calculate($this->cargoBearCard(), -30);

        $this->assertSame(0, $r->workedMinutes);
        $this->assertSame(29100, $r->exGstCents);
    }

    public function test_worked_minutes_between_times_subtracts_break_and_never_goes_negative(): void
    {
        $start = Carbon::parse('2026-12-14 07:00:00');

        $this->assertSame(450, ContractorCostCalculator::workedMinutesBetween($start, $start->copy()->addMinutes(480), 30));
        $this->assertSame(0, ContractorCostCalculator::workedMinutesBetween($start, $start->copy()->addMinutes(20), 30));
        $this->assertSame(0, ContractorCostCalculator::workedMinutesBetween($start, $start->copy()->subHour(), 0));
        $this->assertSame(0, ContractorCostCalculator::workedMinutesBetween($start, null, 0));
        $this->assertSame(0, ContractorCostCalculator::workedMinutesBetween(null, $start, 0));
    }

    public function test_zero_gst_rate(): void
    {
        $r = (new ContractorCostCalculator())->calculate($this->cargoBearCard(['gst_rate' => '0.0000']), 240);

        $this->assertSame(0, $r->gstCents);
        $this->assertSame($r->exGstCents, $r->incGstCents);
    }
}
