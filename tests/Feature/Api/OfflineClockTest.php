<?php

namespace Tests\Feature\Api;

use App\Models\DriverTimesheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

/** Device timestamps for offline clock-on/off from the driver app. */
class OfflineClockTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // 15 Dec 01:00 in Brisbane.
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function contractor(array $card = [])
    {
        $partner = $this->makePartner(card: $card + ['effective_from' => '2026-01-01']);
        $driver = $this->makeContractor($partner);
        Sanctum::actingAs($driver);

        return [$partner, $driver];
    }

    public function test_offline_clock_on_and_off_use_device_times_for_date_rate_and_cost(): void
    {
        // Old card to 14 Dec at $45/h, new card from 15 Dec at $48.50/h.
        [$partner] = $this->contractor(['effective_to' => '2026-12-14', 'hourly_rate_cents' => 4500]);
        $partner->rateCards()->create($this->cargoBearCard(['effective_from' => '2026-12-15'])->getAttributes());

        // Clocked on offline at 10:30pm on the 14th (Brisbane); synced at 1:00am on the 15th.
        $id = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T22:30:00+10:00'])
            ->assertCreated()
            ->assertJsonPath('data.work_date', '2026-12-14')
            ->assertJsonPath('data.started_at', '2026-12-14T12:30:00+00:00')
            ->json('data.id');

        $t = DriverTimesheet::find($id);
        $this->assertSame('2026-12-14 12:30:00', $t->getRawOriginal('started_at'));
        $this->assertSame('2026-12-14 15:00:00', $t->getRawOriginal('received_started_at'));
        $this->assertSame(4500, $t->rateCard->hourly_rate_cents, 'card resolved by the device date, not the sync date');
        $this->assertTrue($t->synced_late);
        $this->assertSame(150, $t->synced_late_minutes);

        // Clocked off offline at 6:30am, synced at 10:00am.
        Carbon::setTestNow(Carbon::parse('2026-12-15 00:00:00', 'UTC'));
        $this->postJson("/api/driver/timesheets/{$id}/clock-off", ['finished_at' => '2026-12-14T20:30:00Z'])
            ->assertOk()
            ->assertJsonPath('data.worked_minutes', 480);

        $t->refresh();
        $this->assertSame('2026-12-14 20:30:00', $t->getRawOriginal('finished_at'));
        $this->assertSame('2026-12-15 00:00:00', $t->getRawOriginal('received_finished_at'));
        $this->assertSame(45000, $t->cost_ex_gst_cents); // (8h + 2h travel) × $45
        $this->assertSame(210, $t->synced_late_minutes);
        $this->assertSame('Synced late (+3h 30m)', $t->syncedLateLabel());
    }

    public function test_without_timestamps_behaviour_is_unchanged(): void
    {
        $this->contractor();

        $id = $this->postJson('/api/driver/timesheets/clock-on')->assertCreated()
            ->assertJsonPath('data.work_date', '2026-12-15')
            ->json('data.id');

        Carbon::setTestNow(now()->addHours(4));
        $this->postJson("/api/driver/timesheets/{$id}/clock-off")->assertOk()->assertJsonPath('data.worked_minutes', 240);

        $t = DriverTimesheet::find($id);
        $this->assertSame($t->getRawOriginal('started_at'), $t->getRawOriginal('received_started_at'));
        $this->assertSame($t->getRawOriginal('finished_at'), $t->getRawOriginal('received_finished_at'));
        $this->assertFalse($t->synced_late);
        $this->assertNull($t->synced_late_minutes);
        $this->assertNull($t->syncedLateLabel());
    }

    public function test_device_time_more_than_five_minutes_ahead_is_rejected(): void
    {
        $this->contractor();

        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T15:06:00Z'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.started_at.0', "The clock-on time is more than 5 minutes in the future. Check the phone's clock.");
        $this->assertSame(0, DriverTimesheet::count());

        // Within the 5-minute drift allowance: accepted.
        $id = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T15:04:00Z'])->assertCreated()->json('data.id');
        $this->assertFalse(DriverTimesheet::find($id)->synced_late);

        Carbon::setTestNow(now()->addHours(3));
        $this->postJson("/api/driver/timesheets/{$id}/clock-off", ['finished_at' => now()->addMinutes(6)->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('finished_at');
    }

    public function test_device_time_older_than_48_hours_is_rejected(): void
    {
        $this->contractor();

        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => now()->subHours(48)->subMinute()->toIso8601String()])
            ->assertUnprocessable()
            ->assertJsonPath('errors.started_at.0', "The clock-on time is more than 48 hours old, so it can't be synced. Ask the office to enter this timesheet.");

        config(['timesheets.max_device_time_age_hours' => 72]);
        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => now()->subHours(49)->toIso8601String()])->assertCreated();
    }

    public function test_clock_off_must_be_after_clock_on_and_within_24_hours(): void
    {
        $this->contractor();
        $id = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T08:00:00Z'])->json('data.id');

        $this->postJson("/api/driver/timesheets/{$id}/clock-off", ['finished_at' => '2026-12-14T07:59:00Z'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.finished_at.0', 'The clock-off time must be after the clock-on time.');
        $this->postJson("/api/driver/timesheets/{$id}/clock-off", ['finished_at' => '2026-12-14T08:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('finished_at');
        $this->assertTrue(DriverTimesheet::find($id)->isOpen());

        // Started 30h ago, clocking off now: span > 24h.
        DriverTimesheet::find($id)->delete();
        $id = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => now()->subHours(30)->toIso8601String()])->json('data.id');
        $this->postJson("/api/driver/timesheets/{$id}/clock-off")
            ->assertUnprocessable()
            ->assertJsonPath('errors.finished_at.0', 'A shift cannot span more than 24 hours. Ask the office to correct this timesheet.');
    }

    public function test_timestamp_needs_an_offset(): void
    {
        $this->contractor();

        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14 06:00:00'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.started_at.0', 'The started at must be an ISO 8601 time with a UTC offset, e.g. 2026-12-14T06:00:00+10:00.');
        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T23:30:00.123+10:00'])->assertCreated();
    }

    public function test_offline_clock_on_cannot_overlap_another_timesheet(): void
    {
        [$partner, $driver] = $this->contractor();
        // Already has a booking 6:00–10:00am on the 14th (Brisbane).
        $existing = DriverTimesheet::create([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-14',
            'started_at' => Carbon::parse('2026-12-14 06:00', 'Australia/Brisbane')->utc(),
            'finished_at' => Carbon::parse('2026-12-14 10:00', 'Australia/Brisbane')->utc(),
        ]);

        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T08:00:00+10:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('started_at');
        $this->assertSame(1, DriverTimesheet::count());

        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T11:00:00+10:00'])->assertCreated();
        $this->assertNotSame($existing->id, DriverTimesheet::latest('id')->value('id'));
    }

    public function test_409_still_returns_the_open_timesheet(): void
    {
        $this->contractor();
        $id = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T13:00:00Z'])->json('data.id');

        $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => '2026-12-14T14:00:00Z'])
            ->assertStatus(409)
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.is_open', true)
            ->assertJsonPath('message', 'Already clocked on.');
    }

    public function test_synced_late_threshold_and_admin_badges(): void
    {
        $this->contractor();

        $onTime = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => now()->subMinutes(9)->toIso8601String()])->json('data.id');
        $this->assertFalse(DriverTimesheet::find($onTime)->synced_late);
        DriverTimesheet::find($onTime)->delete();

        $late = $this->postJson('/api/driver/timesheets/clock-on', ['started_at' => now()->subMinutes(135)->toIso8601String()])->json('data.id');
        $this->assertTrue(DriverTimesheet::find($late)->synced_late);

        $admin = $this->makeAdmin();
        $this->actingAs($admin)->get('/timesheets')->assertOk()->assertSee('Synced late (+2h 15m)');
        $this->actingAs($admin)->get("/timesheets/{$late}/edit")->assertOk()->assertSee('Synced late (+2h 15m)');
    }
}
