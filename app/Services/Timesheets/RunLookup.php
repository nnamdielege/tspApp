<?php

namespace App\Services\Timesheets;

use App\Models\OptimalPath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Runs (OptimalPath) a timesheet can cover: the driver's runs whose derived
 * work date is the timesheet's work date or the day before (runs are often
 * created the day before they are driven).
 */
final class RunLookup
{
    /** @return Collection<int, array{id:int, work_date:string, stops:int, status:string, label:string}> */
    public function candidates(?int $driverId, string $workDate): Collection
    {
        $previous = Carbon::parse($workDate)->subDay()->toDateString();

        return OptimalPath::query()
            ->when($driverId, fn ($q) => $q->where('employee_id', $driverId))
            ->withWorkDateBetween($previous, $workDate)
            ->orderByRaw('COALESCE(started_at, created_at)')
            ->get()
            ->map(fn (OptimalPath $run) => self::describe($run));
    }

    public static function describe(OptimalPath $run): array
    {
        return [
            'id' => $run->id,
            'work_date' => $run->workDate(),
            'stops' => $run->stopCount(),
            'status' => (string) $run->status,
            'label' => sprintf('Run #%d — %s — %d stops (%s)', $run->id, $run->workDate(), $run->stopCount(), $run->status),
        ];
    }
}
