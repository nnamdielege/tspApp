<?php

namespace Tests\Feature\Api;

use App\Models\DriverTimesheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

class DriverTimesheetApiTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    /** Any key that would reveal a rate, a cost, or partner details. */
    private const FORBIDDEN_KEY = '/rate|cost|cents|gst|billable|travel|invoice|allocated|partner/i';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/driver/timesheets')->assertUnauthorized();
        $this->getJson('/api/driver/me')->assertUnauthorized();
        $this->postJson('/api/driver/timesheets/clock-on')->assertUnauthorized();
    }

    // ---- Contractor gating -------------------------------------------------

    public function test_in_house_driver_cannot_clock_on(): void
    {
        $this->makePartner();
        Sanctum::actingAs($this->makeDriver());

        $this->postJson('/api/driver/timesheets/clock-on')
            ->assertForbidden()
            ->assertJsonPath('message', 'Clock-on is for contractor drivers only');
        $this->assertSame(0, DriverTimesheet::count());
    }

    public function test_in_house_driver_starting_a_run_creates_and_attaches_nothing(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        // Even with an open timesheet on record (e.g. entered by an admin), nothing is attached.
        $open = $this->makeTimesheet($partner, $driver, 0, ['finished_at' => null]);
        $run = $this->makeRun($driver);
        Sanctum::actingAs($driver);

        $this->postJson("/api/driver/route/{$run->id}/start")->assertOk();

        $this->assertSame('in_progress', $run->fresh()->status);
        $this->assertSame(1, DriverTimesheet::count());
        $this->assertSame(0, $open->allocations()->count());
    }

    public function test_clock_on_uses_the_drivers_own_partner(): void
    {
        $this->makePartner('Other Partner');
        $cargoBear = $this->makePartner('Cargo Bear');
        $driver = $this->makeContractor($cargoBear);
        Sanctum::actingAs($driver);

        $this->postJson('/api/driver/timesheets/clock-on', ['delivery_partner_id' => 999])->assertCreated();

        $this->assertSame($cargoBear->id, DriverTimesheet::sole()->delivery_partner_id);
    }

    public function test_clock_on_fails_cleanly_when_partner_has_no_active_card(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2099-01-01']);
        Sanctum::actingAs($this->makeContractor($partner));

        $this->postJson('/api/driver/timesheets/clock-on')->assertUnprocessable();
        $this->assertSame(0, DriverTimesheet::count());
    }

    public function test_me_reports_is_contractor_without_partner_details(): void
    {
        $partner = $this->makePartner();

        Sanctum::actingAs($this->makeContractor($partner));
        $contractor = $this->getJson('/api/driver/me')->assertOk()->assertJsonPath('is_contractor', true);
        $this->assertNoCostFields($contractor);

        Sanctum::actingAs($this->makeDriver());
        $this->getJson('/api/driver/me')->assertOk()->assertJsonPath('is_contractor', false);
    }

    public function test_login_response_includes_is_contractor_and_hides_partner(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);

        $response = $this->postJson('/api/login', ['email' => $driver->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.is_contractor', true);

        $this->assertArrayNotHasKey('delivery_partner_id', $response->json('user'));
    }

    // ---- Clock on / off / submit / list ------------------------------------

    public function test_clock_on_creates_a_driver_app_draft_with_runs(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 21:30:00', 'UTC')); // 07:30 on the 15th in Brisbane
        $partner = $this->makePartner(card: ['effective_from' => '2026-12-01']);
        $driver = $this->makeContractor($partner);
        $run = $this->makeRun($driver, 3);
        Sanctum::actingAs($driver);

        $response = $this->postJson('/api/driver/timesheets/clock-on', ['run_ids' => [$run->id]])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.source', 'driver_app')
            ->assertJsonPath('data.work_date', '2026-12-15')
            ->assertJsonPath('data.is_open', true)
            ->assertJsonPath('data.runs.0.id', $run->id)
            ->assertJsonPath('data.runs.0.stops', 3);

        $t = DriverTimesheet::sole();
        $this->assertSame($driver->id, $t->driver_id);
        $this->assertSame($partner->id, $t->delivery_partner_id);
        $this->assertNotNull($t->started_at);
        $this->assertNull($t->finished_at);
        $this->assertSame(1, $t->allocations()->count());
        $this->assertNoCostFields($response);
    }

    public function test_clock_on_rejects_another_drivers_run(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $otherRun = $this->makeRun($this->makeDriver());
        Sanctum::actingAs($driver);

        $this->postJson('/api/driver/timesheets/clock-on', ['run_ids' => [$otherRun->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('run_ids.0');
        $this->assertSame(0, DriverTimesheet::count());
    }

    public function test_clock_on_twice_returns_conflict_with_the_open_timesheet(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($this->makeContractor($partner));

        $first = $this->postJson('/api/driver/timesheets/clock-on')->assertCreated()->json('data.id');
        $second = $this->postJson('/api/driver/timesheets/clock-on')->assertStatus(409);

        $this->assertSame($first, $second->json('data.id'));
        $this->assertNoCostFields($second);
        $this->assertSame(1, DriverTimesheet::count());
    }

    public function test_clock_off_records_finish_and_break_and_calculates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 21:00:00', 'UTC'));
        $partner = $this->makePartner(card: ['effective_from' => '2026-12-01']);
        Sanctum::actingAs($this->makeContractor($partner));

        $id = $this->postJson('/api/driver/timesheets/clock-on')->json('data.id');

        Carbon::setTestNow(Carbon::parse('2026-12-15 04:30:00', 'UTC')); // +7h30
        $response = $this->postJson("/api/driver/timesheets/{$id}/clock-off", ['break_minutes' => 30])
            ->assertOk()
            ->assertJsonPath('data.worked_minutes', 420)
            ->assertJsonPath('data.break_minutes', 30)
            ->assertJsonPath('data.is_open', false);
        $this->assertNoCostFields($response);

        $this->assertSame(43650, DriverTimesheet::find($id)->cost_ex_gst_cents);
        $this->postJson("/api/driver/timesheets/{$id}/clock-off")->assertStatus(409);
    }

    public function test_driver_cannot_touch_another_drivers_timesheet(): void
    {
        $partner = $this->makePartner();
        $other = $this->makeTimesheet($partner, $this->makeContractor($partner), 0, ['finished_at' => null, 'source' => 'driver_app']);
        Sanctum::actingAs($this->makeContractor($partner));

        $this->postJson("/api/driver/timesheets/{$other->id}/clock-off")->assertForbidden();
        $this->postJson("/api/driver/timesheets/{$other->id}/submit")->assertForbidden();
        $this->assertNull($other->fresh()->finished_at);
    }

    public function test_submit_after_clock_off(): void
    {
        // The fixture starts at 14 Dec 07:00 Brisbane; clock-off uses now(), so
        // freeze the clock the same day (an unfrozen clock exceeds the 24h shift limit).
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00', 'Australia/Brisbane'));

        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $open = $this->makeTimesheet($partner, $driver, 0, ['finished_at' => null]);
        Sanctum::actingAs($driver);

        $this->postJson("/api/driver/timesheets/{$open->id}/submit")->assertStatus(409);

        $this->postJson("/api/driver/timesheets/{$open->id}/clock-off")->assertOk();
        $response = $this->postJson("/api/driver/timesheets/{$open->id}/submit")
            ->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->assertNoCostFields($response);
        $this->postJson("/api/driver/timesheets/{$open->id}/submit")->assertStatus(409);
    }

    public function test_index_lists_only_own_timesheets_within_range(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-01-01']);
        $driver = $this->makeContractor($partner);
        $mine1 = $this->makeTimesheet($partner, $driver, 240, ['work_date' => '2026-12-01']);
        $mine2 = $this->makeTimesheet($partner, $driver, 240, ['work_date' => '2026-12-10']);
        $this->makeTimesheet($partner, $this->makeContractor($partner), 240, ['work_date' => '2026-12-10']);
        Sanctum::actingAs($driver);

        $all = $this->getJson('/api/driver/timesheets')->assertOk();
        $this->assertEqualsCanonicalizing([$mine1->id, $mine2->id], array_column($all->json('data'), 'id'));
        $this->assertNoCostFields($all);

        $ranged = $this->getJson('/api/driver/timesheets?from=2026-12-05&to=2026-12-31')->assertOk();
        $this->assertSame([$mine2->id], array_column($ranged->json('data'), 'id'));
    }

    // ---- No costs for drivers ----------------------------------------------

    public function test_no_rate_or_cost_fields_in_any_driver_facing_response(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $run = $this->makeRun($driver, 2);
        Sanctum::actingAs($driver);

        $responses = [];
        $responses[] = $this->getJson('/api/driver/me');
        $responses[] = $clockOn = $this->postJson('/api/driver/timesheets/clock-on', ['run_ids' => [$run->id]]);
        $id = $clockOn->json('data.id');
        $responses[] = $this->getJson('/api/driver/today-route');
        $responses[] = $this->postJson("/api/driver/route/{$run->id}/start");
        $responses[] = $this->postJson("/api/driver/timesheets/{$id}/clock-off", ['break_minutes' => 15]);
        $responses[] = $this->postJson("/api/driver/timesheets/{$id}/submit");
        $responses[] = $this->getJson('/api/driver/timesheets');
        $responses[] = $this->postJson("/api/driver/route/{$run->id}/complete");

        foreach ($responses as $response) {
            $this->assertTrue($response->isSuccessful(), $response->getContent());
            $this->assertNoCostFields($response);
        }

        $this->assertGreaterThan(0, DriverTimesheet::find($id)->cost_ex_gst_cents);
    }

    public function test_cost_fields_appear_only_when_config_flag_allows(): void
    {
        config(['timesheets.expose_costs_to_drivers' => true]);
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $this->makeTimesheet($partner, $driver, 240);
        Sanctum::actingAs($driver);

        $this->getJson('/api/driver/timesheets')
            ->assertOk()
            ->assertJsonPath('data.0.cost_ex_gst_cents', 29100)
            ->assertJsonPath('data.0.cost_inc_gst_cents', 32010)
            ->assertJsonPath('data.0.hourly_rate_cents', 4850);
    }

    // ---- Auto-attach by billing basis --------------------------------------

    public function test_day_basis_attaches_every_run_started_while_clocked_on(): void
    {
        $partner = $this->makePartner(card: ['billing_basis' => 'day']);
        $driver = $this->makeContractor($partner);
        $run1 = $this->makeRun($driver, 2);
        $run2 = $this->makeRun($driver, 4);
        $run3 = $this->makeRun($driver, 1);
        Sanctum::actingAs($driver);

        $id = $this->postJson('/api/driver/timesheets/clock-on', ['run_ids' => [$run1->id]])->json('data.id');

        $this->postJson("/api/driver/route/{$run1->id}/start")->assertOk(); // already attached: no duplicate
        $this->postJson("/api/driver/route/{$run2->id}/start")->assertOk();
        $this->postJson("/api/driver/route/{$run3->id}/start")->assertOk();

        $t = DriverTimesheet::find($id);
        $this->assertEqualsCanonicalizing([$run1->id, $run2->id, $run3->id], $t->allocations()->pluck('allocatable_id')->all());
        $this->assertSame(['run'], $t->allocations()->distinct()->pluck('allocatable_type')->all());
        $this->assertSame($t->cost_ex_gst_cents, (int) $t->allocations()->sum('allocated_cost_ex_gst_cents'));
    }

    public static function singleRunBases(): array
    {
        return ['run basis' => ['run'], 'job basis' => ['job']];
    }

    #[DataProvider('singleRunBases')]
    public function test_single_run_basis_attaches_only_the_first_run_started(string $basis): void
    {
        $partner = $this->makePartner(card: ['billing_basis' => $basis]);
        $driver = $this->makeContractor($partner);
        $run1 = $this->makeRun($driver);
        $run2 = $this->makeRun($driver);
        Sanctum::actingAs($driver);

        $id = $this->postJson('/api/driver/timesheets/clock-on')->assertCreated()->json('data.id');
        $this->assertSame($basis, DriverTimesheet::find($id)->billing_basis);

        $this->postJson("/api/driver/route/{$run1->id}/start")->assertOk();
        $this->postJson("/api/driver/route/{$run2->id}/start")->assertOk();

        $this->assertSame([$run1->id], DriverTimesheet::find($id)->allocations()->pluck('allocatable_id')->all());
    }

    #[DataProvider('singleRunBases')]
    public function test_single_run_basis_never_adds_to_a_booked_run(string $basis): void
    {
        $partner = $this->makePartner(card: ['billing_basis' => $basis]);
        $driver = $this->makeContractor($partner);
        $booked = $this->makeRun($driver);
        $other = $this->makeRun($driver);
        Sanctum::actingAs($driver);

        $id = $this->postJson('/api/driver/timesheets/clock-on', ['run_ids' => [$booked->id]])->json('data.id');
        $this->postJson("/api/driver/route/{$other->id}/start")->assertOk();

        $this->assertSame([$booked->id], DriverTimesheet::find($id)->allocations()->pluck('allocatable_id')->all());
    }

    #[DataProvider('singleRunBases')]
    public function test_single_run_basis_rejects_several_runs_at_clock_on(string $basis): void
    {
        $partner = $this->makePartner(card: ['billing_basis' => $basis]);
        $driver = $this->makeContractor($partner);
        $a = $this->makeRun($driver);
        $b = $this->makeRun($driver);
        Sanctum::actingAs($driver);

        $this->postJson('/api/driver/timesheets/clock-on', ['run_ids' => [$a->id, $b->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('run_ids');
        $this->assertSame(0, DriverTimesheet::count());
    }

    public function test_starting_a_run_without_an_open_timesheet_attaches_nothing(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $closed = $this->makeTimesheet($partner, $driver, 240);
        $run = $this->makeRun($driver);
        Sanctum::actingAs($driver);

        $this->postJson("/api/driver/route/{$run->id}/start")->assertOk();

        $this->assertSame(0, $closed->allocations()->count());
    }

    public function test_starting_a_run_does_not_attach_to_another_drivers_open_timesheet(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $otherOpen = $this->makeTimesheet($partner, $this->makeContractor($partner), 0, ['finished_at' => null]);
        $run = $this->makeRun($driver);
        Sanctum::actingAs($driver);

        $this->postJson("/api/driver/route/{$run->id}/start")->assertOk();

        $this->assertSame(0, $otherOpen->allocations()->count());
    }

    private function assertNoCostFields(TestResponse $response): void
    {
        $offending = [];
        $walk = function ($value, string $path) use (&$walk, &$offending) {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $child) {
                if (is_string($key) && preg_match(self::FORBIDDEN_KEY, $key)) {
                    $offending[] = $path.$key;
                }
                $walk($child, $path.$key.'.');
            }
        };
        $walk($response->json() ?? [], '');

        $this->assertSame([], $offending, 'Driver-facing response exposes rate/cost/partner fields: '.implode(', ', $offending));
    }
}
