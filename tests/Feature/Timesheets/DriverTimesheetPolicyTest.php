<?php

namespace Tests\Feature\Timesheets;

use App\Models\User;
use App\Policies\DriverTimesheetPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

class DriverTimesheetPolicyTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    public function test_manage_timesheets_gate_is_admin_only(): void
    {
        $this->assertTrue(Gate::forUser($this->makeAdmin())->allows('manageTimesheets'));
        $this->assertFalse(Gate::forUser($this->makeDriver())->allows('manageTimesheets'));
        $this->assertFalse(Gate::forUser(User::factory()->create(['role' => 'employee']))->allows('manageTimesheets'));
        $this->assertFalse(Gate::forUser(User::factory()->create(['role' => 'manager']))->allows('manageTimesheets'));
        $this->assertSame(['admin'], DriverTimesheetPolicy::MANAGER_ROLES);
    }

    public function test_admin_abilities_follow_status(): void
    {
        $admin = $this->makeAdmin();
        $t = $this->makeTimesheet($this->makePartner(), $this->makeDriver(), 240);

        $this->assertTrue($admin->can('create', $t::class));
        $this->assertTrue($admin->can('update', $t));
        $this->assertTrue($admin->can('approve', $t));
        $this->assertFalse($admin->can('markInvoiced', $t));
        $this->assertFalse($admin->can('revertToDraft', $t));
        $this->assertTrue($admin->can('viewCosts', $t));

        $t->forceFill(['status' => 'approved'])->save();

        $this->assertFalse($admin->can('update', $t));
        $this->assertFalse($admin->can('delete', $t));
        $this->assertFalse($admin->can('approve', $t));
        $this->assertTrue($admin->can('markInvoiced', $t));
        $this->assertTrue($admin->can('revertToDraft', $t));
    }

    public function test_driver_can_only_view_and_submit_their_own(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        $other = $this->makeDriver();
        $own = $this->makeTimesheet($partner, $driver, 240);
        $theirs = $this->makeTimesheet($partner, $other, 240);

        $this->assertTrue($driver->can('view', $own));
        $this->assertTrue($driver->can('submit', $own));
        $this->assertFalse($driver->can('view', $theirs));
        $this->assertFalse($driver->can('submit', $theirs));

        $this->assertFalse($driver->can('create', $own::class));
        $this->assertFalse($driver->can('update', $own));
        $this->assertFalse($driver->can('delete', $own));
        $this->assertFalse($driver->can('approve', $own));
        $this->assertFalse($driver->can('revertToDraft', $own));
        $this->assertFalse($driver->can('viewCosts', $own));
    }

    public function test_driver_clock_off_only_when_open(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        $open = $this->makeTimesheet($partner, $driver, 0, ['finished_at' => null]);
        $closed = $this->makeTimesheet($partner, $driver, 240);

        $this->assertTrue($driver->can('clockOff', $open));
        $this->assertFalse($driver->can('clockOff', $closed));
        $this->assertFalse($driver->can('submit', $open), 'cannot submit before clocking off');
    }

    public function test_cost_visibility_flag_for_drivers(): void
    {
        $driver = $this->makeDriver();
        $t = $this->makeTimesheet($this->makePartner(), $driver, 240);

        config(['timesheets.expose_costs_to_drivers' => true]);
        $this->assertTrue($driver->can('viewCosts', $t));
    }
}
