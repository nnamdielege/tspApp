<?php

namespace App\Services\Timesheets;

use App\Models\DriverTimesheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Duplicate guard (warn, never block): other timesheets for the same driver
 * whose time window overlaps this one. A timesheet without both times is
 * treated as covering its whole work date; an open one (no finish) runs to
 * "now" for comparison.
 */
final class OverlapDetector
{
    /** @return Collection<int, DriverTimesheet> */
    public function find(?int $driverId, ?string $driverName, string $workDate, ?Carbon $start, ?Carbon $finish, ?int $excludeId = null): Collection
    {
        if (! $driverId && ! $driverName) {
            return collect();
        }

        [$from, $to] = $this->window($workDate, $start, $finish);
        $previous = Carbon::parse($workDate)->subDay()->toDateString();
        $next = Carbon::parse($workDate)->addDay()->toDateString();

        return DriverTimesheet::query()
            ->when($driverId,
                fn ($q) => $q->where('driver_id', $driverId),
                fn ($q) => $q->whereNull('driver_id')->whereRaw('LOWER(driver_name) = ?', [mb_strtolower(trim($driverName))]))
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            ->whereBetween('work_date', [$previous, $next])
            ->get()
            ->filter(function (DriverTimesheet $other) use ($from, $to) {
                [$oFrom, $oTo] = $this->window((string) $other->work_date, $other->started_at, $other->finished_at);

                return $oFrom->lt($to) && $from->lt($oTo);
            })
            ->values();
    }

    /** @param Collection<int, DriverTimesheet> $overlaps */
    public static function messages(Collection $overlaps): array
    {
        $tz = config('timesheets.timezone');

        return $overlaps->map(fn (DriverTimesheet $t) => sprintf(
            'Possible duplicate: timesheet #%d on %s (%s%s, %s) overlaps this one.',
            $t->id,
            $t->work_date,
            $t->started_at ? $t->started_at->copy()->setTimezone($tz)->format('g:ia') : 'no start',
            $t->started_at ? '–'.($t->finished_at ? $t->finished_at->copy()->setTimezone($tz)->format('g:ia') : 'open') : '',
            $t->status,
        ))->all();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function window(string $workDate, ?Carbon $start, ?Carbon $finish): array
    {
        if ($start === null) {
            $tz = config('timesheets.timezone');
            $dayStart = Carbon::parse($workDate, $tz)->startOfDay();

            return [$dayStart->copy()->utc(), $dayStart->copy()->addDay()->utc()];
        }

        $end = $finish ?? now();

        return [$start->copy()->utc(), ($end->lt($start) ? $start : $end)->copy()->utc()];
    }
}
