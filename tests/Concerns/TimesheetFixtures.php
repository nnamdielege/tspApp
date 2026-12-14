<?php

namespace Tests\Concerns;

use App\Models\DeliveryPartner;
use App\Models\DriverTimesheet;
use App\Models\OptimalPath;
use App\Models\PartnerRateCard;
use App\Models\User;
use Illuminate\Support\Carbon;

trait TimesheetFixtures
{
    /** Cargo Bear terms, unsaved (for pure calculator tests). */
    protected function cargoBearCard(array $overrides = []): PartnerRateCard
    {
        return new PartnerRateCard(array_merge([
            'hourly_rate_cents' => 4850,
            'min_billable_minutes' => 240,
            'travel_start_minutes' => 60,
            'travel_end_minutes' => 60,
            'travel_counts_toward_minimum' => false,
            'rounding_increment_minutes' => 15,
            'rounding_mode' => 'up',
            'gst_rate' => '0.1000',
            'billing_basis' => 'day',
            'effective_from' => '2026-01-01',
        ], $overrides));
    }

    protected function makePartner(string $name = 'Cargo Bear', array $card = []): DeliveryPartner
    {
        $partner = DeliveryPartner::create(['name' => $name, 'is_active' => true]);
        $partner->rateCards()->create($this->cargoBearCard($card)->getAttributes());

        return $partner;
    }

    protected function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    protected function makeDriver(): User
    {
        return User::factory()->create(['role' => 'driver']);
    }

    /** A driver linked to a delivery partner (may clock on). */
    protected function makeContractor(DeliveryPartner $partner): User
    {
        $user = User::factory()->create(['role' => 'driver']);
        $user->forceFill(['delivery_partner_id' => $partner->id])->save();

        return $user;
    }

    protected function makeRun(User $driver, int $stops = 2, array $attributes = []): OptimalPath
    {
        $locations = [];
        for ($i = 1; $i <= $stops; $i++) {
            $locations[] = ['address' => "Stop {$i}", 'lat' => -27.4 - $i / 100, 'lng' => 153.0 + $i / 100];
        }

        return OptimalPath::create(array_merge([
            'user_id' => $driver->id,
            'employee_id' => $driver->id,
            'optimal_path' => 'path',
            'total_weight' => '10 kilometers.',
            'optimize_type' => 'distance',
            'status' => 'planned',
            'locations' => $locations,
        ], $attributes));
    }

    /** A timesheet with $workedMinutes between start and finish (no break). */
    protected function makeTimesheet(DeliveryPartner $partner, ?User $driver, int $workedMinutes, array $attributes = []): DriverTimesheet
    {
        $start = Carbon::parse('2026-12-14 07:00:00', 'Australia/Brisbane')->utc();

        return DriverTimesheet::create(array_merge([
            'delivery_partner_id' => $partner->id,
            'driver_id' => $driver?->id,
            'driver_name' => $driver ? null : 'Agency Driver',
            'work_date' => '2026-12-14',
            'started_at' => $start,
            'finished_at' => $start->copy()->addMinutes($workedMinutes),
        ], $attributes));
    }
}
