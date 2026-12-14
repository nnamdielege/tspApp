<?php

namespace App\Policies;

use App\Models\DriverTimesheet;
use App\Models\User;

class DriverTimesheetPolicy
{
    /**
     * Roles that create, approve and unlock timesheets and manage rate cards.
     * Adding a role (e.g. 'manager') later is a one-line change here.
     */
    public const MANAGER_ROLES = ['admin'];

    /** Also registered as the 'manageTimesheets' gate. */
    public static function manageTimesheets(User $user): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function viewAny(User $user): bool
    {
        return true; // drivers are scoped to their own rows by the controllers
    }

    public function view(User $user, DriverTimesheet $timesheet): bool
    {
        return self::manageTimesheets($user) || $this->owns($user, $timesheet);
    }

    public function create(User $user): bool
    {
        return self::manageTimesheets($user);
    }

    public function update(User $user, DriverTimesheet $timesheet): bool
    {
        return self::manageTimesheets($user) && ! $timesheet->isLocked();
    }

    public function delete(User $user, DriverTimesheet $timesheet): bool
    {
        return self::manageTimesheets($user) && ! $timesheet->isLocked();
    }

    public function clockOff(User $user, DriverTimesheet $timesheet): bool
    {
        return $this->owns($user, $timesheet) && $timesheet->isOpen();
    }

    public function submit(User $user, DriverTimesheet $timesheet): bool
    {
        return (self::manageTimesheets($user) || $this->owns($user, $timesheet))
            && $timesheet->status === 'draft'
            && $timesheet->started_at !== null
            && $timesheet->finished_at !== null;
    }

    public function approve(User $user, DriverTimesheet $timesheet): bool
    {
        return self::manageTimesheets($user)
            && in_array($timesheet->status, ['draft', 'submitted'], true)
            && $timesheet->finished_at !== null;
    }

    public function markInvoiced(User $user, DriverTimesheet $timesheet): bool
    {
        return self::manageTimesheets($user) && $timesheet->status === 'approved';
    }

    public function revertToDraft(User $user, DriverTimesheet $timesheet): bool
    {
        return self::manageTimesheets($user) && $timesheet->status !== 'draft';
    }

    /** Rate and cost fields: managers always; drivers only if the config flag allows. */
    public function viewCosts(User $user, ?DriverTimesheet $timesheet = null): bool
    {
        return self::manageTimesheets($user) || (bool) config('timesheets.expose_costs_to_drivers');
    }

    private function owns(User $user, DriverTimesheet $timesheet): bool
    {
        return $timesheet->driver_id !== null && (int) $timesheet->driver_id === (int) $user->id;
    }
}
