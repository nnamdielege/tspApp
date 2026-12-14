<?php

namespace App\Listeners;

use App\Events\RunStarted;
use App\Models\DriverTimesheet;
use App\Models\User;
use App\Services\Timesheets\TimesheetAllocator;

/**
 * When a contractor driver starts a run while clocked on (an open draft
 * timesheet), attach it according to the timesheet's billing basis:
 *   day      - attach every run started while clocked on;
 *   run/job  - one run per timesheet: attach the first run started only if
 *              the timesheet has no run yet, otherwise do nothing.
 * In-house drivers (no delivery partner) are ignored.
 */
class AttachStartedRunToOpenTimesheet
{
    public function __construct(private TimesheetAllocator $allocator)
    {
    }

    public function handle(RunStarted $event): void
    {
        $driver = $event->run->employee_id ? User::find($event->run->employee_id) : null;

        if (! $driver || ! $driver->isContractor()) {
            return;
        }

        $timesheet = DriverTimesheet::openFor($driver->id)->latest('started_at')->first();

        if (! $timesheet || ! self::accepts($timesheet, $event->run->getKey())) {
            return;
        }

        $allocation = $timesheet->attachRun($event->run);

        if ($allocation->wasRecentlyCreated) {
            $this->allocator->apply($timesheet);
        }
    }

    private static function accepts(DriverTimesheet $timesheet, int $runId): bool
    {
        if ($timesheet->billing_basis === 'day') {
            return true;
        }

        // run / job: a single run per timesheet.
        return ! $timesheet->allocations()->exists();
    }
}
