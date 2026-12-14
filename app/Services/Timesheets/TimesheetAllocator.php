<?php

namespace App\Services\Timesheets;

use App\Models\DriverTimesheet;

/**
 * Splits a timesheet's cost_ex_gst across its allocations:
 *   1. by allocated_minutes, when every row has minutes (and they sum > 0);
 *   2. otherwise by number of stops per run (when they sum > 0);
 *   3. otherwise evenly.
 * The last row absorbs the rounding remainder, so the rows always sum to the
 * timesheet total exactly.
 */
final class TimesheetAllocator
{
    public const BY_MINUTES = 'minutes';
    public const BY_STOPS = 'stops';
    public const EVENLY = 'even';

    /**
     * @param  array<int|string, array{minutes: ?int, stops: int}>  $rows
     * @return array{method: string, amounts: array<int|string, int>}
     */
    public function split(int $totalCents, array $rows): array
    {
        if ($rows === []) {
            return ['method' => self::EVENLY, 'amounts' => []];
        }

        $minutes = array_map(fn ($r) => $r['minutes'], $rows);
        $stops = array_map(fn ($r) => max(0, (int) $r['stops']), $rows);

        if (! in_array(null, $minutes, true) && array_sum($minutes) > 0) {
            $method = self::BY_MINUTES;
            $weights = array_map(fn ($m) => max(0, (int) $m), $minutes);
        } elseif (array_sum($stops) > 0) {
            $method = self::BY_STOPS;
            $weights = $stops;
        } else {
            $method = self::EVENLY;
            $weights = array_fill_keys(array_keys($rows), 1);
        }

        return ['method' => $method, 'amounts' => self::distribute($totalCents, $weights)];
    }

    /** Recalculate and persist allocated_cost_ex_gst_cents for a timesheet's allocations. */
    public function apply(DriverTimesheet $timesheet): void
    {
        $allocations = $timesheet->allocations()->with('allocatable')->orderBy('id')->get();

        if ($allocations->isEmpty()) {
            return;
        }

        $rows = [];
        foreach ($allocations as $allocation) {
            $rows[$allocation->id] = [
                'minutes' => $allocation->allocated_minutes,
                'stops' => $allocation->stopCount(),
            ];
        }

        $amounts = $this->split((int) $timesheet->cost_ex_gst_cents, $rows)['amounts'];

        foreach ($allocations as $allocation) {
            if ($allocation->allocated_cost_ex_gst_cents !== $amounts[$allocation->id]) {
                $allocation->update(['allocated_cost_ex_gst_cents' => $amounts[$allocation->id]]);
            }
        }
    }

    /**
     * @param  array<int|string, int>  $weights
     * @return array<int|string, int>
     */
    private static function distribute(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $keys = array_keys($weights);
        $last = end($keys);
        $amounts = [];
        $assigned = 0;

        foreach ($weights as $key => $weight) {
            if ($key === $last) {
                $amounts[$key] = $total - $assigned;
                break;
            }
            $amounts[$key] = intdiv(2 * $total * $weight + $sum, 2 * $sum);
            $assigned += $amounts[$key];
        }

        return $amounts;
    }
}
