<?php

namespace App\Services\Timesheets;

/**
 * Immutable result of ContractorCostCalculator. Minutes and cents are integers.
 */
final class CostBreakdown
{
    public function __construct(
        public readonly int $rawWorkedMinutes,
        public readonly int $workedMinutes,
        public readonly int $minimumMinutes,
        public readonly bool $minimumApplied,
        public readonly bool $travelCountsTowardMinimum,
        public readonly int $billableWorkMinutes,
        public readonly int $travelStartMinutes,
        public readonly int $travelEndMinutes,
        public readonly int $travelMinutes,
        public readonly int $totalBillableMinutes,
        public readonly int $hourlyRateCents,
        public readonly string $gstRate,
        public readonly int $exGstCents,
        public readonly int $gstCents,
        public readonly int $incGstCents,
    ) {
    }

    /** The fields persisted on a driver_timesheets row. */
    public function timesheetAttributes(): array
    {
        return [
            'worked_minutes' => $this->workedMinutes,
            'billable_work_minutes' => $this->billableWorkMinutes,
            'travel_minutes' => $this->travelMinutes,
            'total_billable_minutes' => $this->totalBillableMinutes,
            'cost_ex_gst_cents' => $this->exGstCents,
            'gst_cents' => $this->gstCents,
            'cost_inc_gst_cents' => $this->incGstCents,
        ];
    }

    public function toArray(): array
    {
        return [
            'raw_worked_minutes' => $this->rawWorkedMinutes,
            'worked_minutes' => $this->workedMinutes,
            'minimum_minutes' => $this->minimumMinutes,
            'minimum_applied' => $this->minimumApplied,
            'travel_counts_toward_minimum' => $this->travelCountsTowardMinimum,
            'billable_work_minutes' => $this->billableWorkMinutes,
            'travel_start_minutes' => $this->travelStartMinutes,
            'travel_end_minutes' => $this->travelEndMinutes,
            'travel_minutes' => $this->travelMinutes,
            'total_billable_minutes' => $this->totalBillableMinutes,
            'total_billable_hours' => round($this->totalBillableMinutes / 60, 2),
            'hourly_rate_cents' => $this->hourlyRateCents,
            'gst_rate' => $this->gstRate,
            'cost_ex_gst_cents' => $this->exGstCents,
            'gst_cents' => $this->gstCents,
            'cost_inc_gst_cents' => $this->incGstCents,
        ];
    }
}
