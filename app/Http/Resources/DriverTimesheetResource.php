<?php

namespace App\Http\Resources;

use App\Models\DriverTimesheetAllocation;
use App\Models\OptimalPath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Driver-facing timesheet. Rate/cost fields are only included when the
 * DriverTimesheetPolicy::viewCosts check passes (off for drivers by default).
 *
 * @mixin \App\Models\DriverTimesheet
 */
class DriverTimesheetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $showCosts = (bool) $request->user()?->can('viewCosts', $this->resource);

        return [
            'id' => $this->id,
            'work_date' => $this->work_date,
            'billing_basis' => $this->billing_basis,
            'status' => $this->status,
            'source' => $this->source,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'break_minutes' => $this->break_minutes,
            'worked_minutes' => $this->worked_minutes,
            'is_open' => $this->isOpen(),
            'runs' => $this->allocations
                ->filter(fn (DriverTimesheetAllocation $a) => $a->allocatable instanceof OptimalPath)
                ->map(fn (DriverTimesheetAllocation $a) => [
                    'id' => $a->allocatable->id,
                    'work_date' => $a->allocatable->workDate(),
                    'stops' => $a->allocatable->stopCount(),
                ])->values(),
            $this->mergeWhen($showCosts, fn () => [
                'billable_work_minutes' => $this->billable_work_minutes,
                'travel_minutes' => $this->travel_minutes,
                'total_billable_minutes' => $this->total_billable_minutes,
                'hourly_rate_cents' => $this->rateCard?->hourly_rate_cents,
                'cost_ex_gst_cents' => $this->cost_ex_gst_cents,
                'gst_cents' => $this->gst_cents,
                'cost_inc_gst_cents' => $this->cost_inc_gst_cents,
            ]),
        ];
    }
}
