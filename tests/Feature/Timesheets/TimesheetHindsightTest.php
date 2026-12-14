<?php

namespace Tests\Feature\Timesheets;

use App\Models\DriverTimesheet;
use App\Models\PartnerRateCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

/**
 * Admin hindsight entry and correction, stale open timesheets, in-progress
 * labelling, contractor assignment.
 */
class TimesheetHindsightTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 02:00:00', 'UTC')); // 12:00 Brisbane, 14 Dec
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entry(array $overrides = []): array
    {
        return array_merge([
            'work_date' => '2026-12-10',
            'started_at' => '06:00',
            'finished_at' => '13:30',
            'break_minutes' => 30,
        ], $overrides);
    }

    // ---- a/b. Hindsight entry ------------------------------------------------

    public function test_backdated_entry_uses_the_rate_card_effective_on_its_work_date(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-01-01', 'effective_to' => '2026-11-30', 'hourly_rate_cents' => 4500]);
        $partner->rateCards()->create($this->cargoBearCard(['effective_from' => '2026-12-01'])->getAttributes());
        $older = PartnerRateCard::where('effective_from', '2026-01-01')->sole();
        $admin = $this->makeAdmin();

        // Preview agrees with the save path.
        $this->actingAs($admin)->postJson('/timesheets/preview', $this->entry([
            'delivery_partner_id' => $partner->id, 'work_date' => '2026-11-20',
        ]))->assertOk()
            ->assertJsonPath('rate_card.id', $older->id)
            ->assertJsonPath('breakdown.cost_ex_gst_cents', 40500); // (7h + 2h) × $45

        $this->actingAs($admin)->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Paper Timesheet', 'work_date' => '2026-11-20',
        ]))->assertSessionHasNoErrors();

        $t = DriverTimesheet::sole();
        $this->assertSame($older->id, $t->partner_rate_card_id);
        $this->assertSame(420, $t->worked_minutes);
        $this->assertSame(40500, $t->cost_ex_gst_cents);
        $this->assertSame(4050, $t->gst_cents);
    }

    public function test_times_are_brisbane_local_and_stored_as_utc(): void
    {
        $partner = $this->makePartner();

        $this->actingAs($this->makeAdmin())->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Agency',
        ]))->assertSessionHasNoErrors();

        $t = DriverTimesheet::sole();
        $this->assertSame('2026-12-09 20:00:00', $t->getRawOriginal('started_at'));
        $this->assertSame('2026-12-10 03:30:00', $t->getRawOriginal('finished_at'));
    }

    public function test_overnight_shift_finishes_the_next_day(): void
    {
        $partner = $this->makePartner();
        $admin = $this->makeAdmin();
        $payload = $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Night Driver',
            'started_at' => '22:00', 'finished_at' => '06:15', 'break_minutes' => 0,
        ]);

        $this->actingAs($admin)->postJson('/timesheets/preview', $payload)->assertOk()
            ->assertJsonPath('times.overnight', true)
            ->assertJsonPath('times.span_minutes', 495)
            ->assertJsonPath('times.finish_local', 'Fri 11 Dec, 6:15am')
            ->assertJsonPath('breakdown.worked_minutes', 495);

        $this->actingAs($admin)->post('/timesheets', $payload)->assertSessionHasNoErrors();

        $t = DriverTimesheet::sole();
        $this->assertSame('2026-12-10 12:00:00', $t->getRawOriginal('started_at'));
        $this->assertSame('2026-12-10 20:15:00', $t->getRawOriginal('finished_at'));
        $this->assertSame(495, $t->worked_minutes);
        $this->assertSame(49713, $t->cost_ex_gst_cents); // (8h15 + 2h travel) × $48.50 = 497.125 → $497.13
    }

    public function test_shift_longer_than_24_hours_is_rejected(): void
    {
        $partner = $this->makePartner();
        $admin = $this->makeAdmin();
        $payload = $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Agency',
            'started_at' => '2026-12-10T06:00', 'finished_at' => '2026-12-11T06:01',
        ]);

        $this->actingAs($admin)->post('/timesheets', $payload)->assertSessionHasErrors('finished_at');
        $this->actingAs($admin)->postJson('/timesheets/preview', $payload)->assertStatus(422);
        $this->assertSame(0, DriverTimesheet::count());

        // Exactly 24h is allowed.
        $this->actingAs($admin)->post('/timesheets', ['finished_at' => '2026-12-11T06:00'] + $payload)->assertSessionHasNoErrors();
    }

    public function test_future_work_date_is_rejected(): void
    {
        $partner = $this->makePartner();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Agency', 'work_date' => '2026-12-15',
        ]))->assertSessionHasErrors(['work_date' => 'The work date cannot be in the future.']);

        $this->actingAs($admin)->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Agency', 'work_date' => '2026-12-14',
        ]))->assertSessionHasNoErrors();
    }

    public function test_finish_without_start_is_rejected(): void
    {
        $partner = $this->makePartner();

        $this->actingAs($this->makeAdmin())->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Agency', 'started_at' => '',
        ]))->assertSessionHasErrors('started_at');
    }

    public function test_linked_driver_must_be_a_contractor_of_the_partner(): void
    {
        $cargoBear = $this->makePartner('Cargo Bear');
        $other = $this->makePartner('Other');
        $admin = $this->makeAdmin();

        $inHouse = $this->makeDriver();
        $otherContractor = $this->makeContractor($other);
        $ours = $this->makeContractor($cargoBear);

        foreach ([$inHouse, $otherContractor] as $driver) {
            $this->actingAs($admin)->post('/timesheets', $this->entry([
                'delivery_partner_id' => $cargoBear->id, 'driver_id' => $driver->id,
            ]))->assertSessionHasErrors('driver_id');
        }

        $this->actingAs($admin)->post('/timesheets', $this->entry([
            'delivery_partner_id' => $cargoBear->id, 'driver_id' => $ours->id,
        ]))->assertSessionHasNoErrors();

        // The form lists only contractor drivers.
        $this->actingAs($admin)->get('/timesheets/create')->assertOk()
            ->assertSee($ours->name)->assertSee($otherContractor->name)->assertDontSee($inHouse->name);
    }

    // ---- c. Runs for a backdated date ----------------------------------------

    public function test_runs_list_for_a_backdated_date(): void
    {
        $driver = $this->makeContractor($this->makePartner());
        $onDate = $this->makeRun($driver);
        $onDate->forceFill(['created_at' => Carbon::parse('2026-06-02 22:00:00', 'UTC')])->save(); // 3 Jun 08:00 Bne
        $dayBefore = $this->makeRun($driver);
        $dayBefore->forceFill(['created_at' => Carbon::parse('2026-06-01 15:00:00', 'UTC')])->save(); // 2 Jun 01:00 Bne
        $tooEarly = $this->makeRun($driver);
        $tooEarly->forceFill(['created_at' => Carbon::parse('2026-06-01 13:00:00', 'UTC')])->save(); // 1 Jun 23:00 Bne

        $runs = $this->actingAs($this->makeAdmin())
            ->getJson("/timesheets/runs?driver_id={$driver->id}&work_date=2026-06-03")
            ->assertOk()->json('runs');

        $this->assertEqualsCanonicalizing(
            [[$onDate->id, '2026-06-03'], [$dayBefore->id, '2026-06-02']],
            array_map(fn ($r) => [$r['id'], $r['work_date']], $runs),
        );
    }

    // ---- d. Correcting driver_app timesheets ---------------------------------

    private function driverAppTimesheet(): array
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        // Driver clocked 6:02am–1:15pm Brisbane on 10 Dec.
        $t = DriverTimesheet::create([
            'delivery_partner_id' => $partner->id,
            'driver_id' => $driver->id,
            'work_date' => '2026-12-10',
            'started_at' => Carbon::parse('2026-12-10 06:02', 'Australia/Brisbane')->utc(),
            'finished_at' => Carbon::parse('2026-12-10 13:15', 'Australia/Brisbane')->utc(),
            'source' => 'driver_app',
            'status' => 'submitted',
        ]);

        return [$partner, $driver, $t];
    }

    public function test_edit_reason_is_required_to_change_a_driver_app_timesheets_times(): void
    {
        [$partner, $driver, $t] = $this->driverAppTimesheet();
        $admin = $this->makeAdmin();
        $payload = $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id,
            'started_at' => '06:00', 'finished_at' => '13:30', 'break_minutes' => 0,
        ]);

        $this->actingAs($admin)->put("/timesheets/{$t->id}", $payload)->assertSessionHasErrors('edit_reason');
        $this->assertSame('2026-12-10 03:15:00', $t->fresh()->getRawOriginal('finished_at'));
        $this->assertNull($t->fresh()->original_started_at);

        // Unchanged times (e.g. only notes edited) need no reason.
        $this->actingAs($admin)->put("/timesheets/{$t->id}", [
            'started_at' => '06:02', 'finished_at' => '13:15', 'notes' => 'checked',
        ] + $payload)->assertSessionHasNoErrors();
        $this->assertNull($t->fresh()->edited_at);

        // Manual entries never need a reason.
        $manual = $this->makeTimesheet($partner, $driver, 240, ['work_date' => '2026-12-09']);
        $this->actingAs($admin)->put("/timesheets/{$manual->id}", ['work_date' => '2026-12-09'] + $payload)->assertSessionHasNoErrors();
    }

    public function test_originals_are_kept_after_admin_edits(): void
    {
        [$partner, $driver, $t] = $this->driverAppTimesheet();
        $admin = $this->makeAdmin();
        $payload = $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'break_minutes' => 0,
        ]);

        $this->actingAs($admin)->put("/timesheets/{$t->id}", [
            'started_at' => '06:00', 'finished_at' => '13:30', 'edit_reason' => 'Clocked off late, confirmed by phone',
        ] + $payload)->assertSessionHasNoErrors();

        $t->refresh();
        $this->assertSame('2026-12-09 20:02:00', $t->getRawOriginal('original_started_at'));
        $this->assertSame('2026-12-10 03:15:00', $t->getRawOriginal('original_finished_at'));
        $this->assertSame(0, $t->original_break_minutes);
        $this->assertSame('2026-12-09 20:00:00', $t->getRawOriginal('started_at'));
        $this->assertSame($admin->id, $t->edited_by);
        $this->assertSame('submitted', $t->status);
        $this->assertSame(450, $t->worked_minutes);

        $summary = 'Driver: 6:02am–1:15pm → Adjusted: 6:00am–1:30pm (Clocked off late, confirmed by phone)';
        $this->assertSame($summary, $t->adjustmentSummary());
        $this->actingAs($admin)->get("/timesheets/{$t->id}/edit")->assertOk()->assertSee($summary);

        // A second edit keeps the driver's originals and records the new reason.
        $this->actingAs($admin)->put("/timesheets/{$t->id}", [
            'started_at' => '05:45', 'finished_at' => '13:30', 'edit_reason' => 'Gate log shows 5:45',
        ] + $payload)->assertSessionHasNoErrors();

        $t->refresh();
        $this->assertSame('2026-12-09 20:02:00', $t->getRawOriginal('original_started_at'));
        $this->assertSame('Gate log shows 5:45', $t->edit_reason);
    }

    public function test_approved_driver_app_timesheet_stays_locked(): void
    {
        [$partner, $driver, $t] = $this->driverAppTimesheet();
        $t->forceFill(['status' => 'approved'])->save();

        $this->actingAs($this->makeAdmin())->put("/timesheets/{$t->id}", $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'edit_reason' => 'x',
        ]))->assertForbidden();
        $this->assertNull($t->fresh()->edited_at);
    }

    // ---- e. Duplicate guard --------------------------------------------------

    public function test_overlapping_timesheet_warns_but_does_not_block(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $existing = DriverTimesheet::create([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-10',
            'started_at' => Carbon::parse('2026-12-10 05:00', 'Australia/Brisbane')->utc(),
            'finished_at' => Carbon::parse('2026-12-10 09:00', 'Australia/Brisbane')->utc(),
        ]);
        $admin = $this->makeAdmin();
        $payload = $this->entry(['delivery_partner_id' => $partner->id, 'driver_id' => $driver->id]); // 06:00–13:30

        $preview = $this->actingAs($admin)->postJson('/timesheets/preview', $payload)->assertOk();
        $this->assertCount(1, $preview->json('warnings'));
        $this->assertStringContainsString("#{$existing->id}", $preview->json('warnings.0'));

        $this->actingAs($admin)->post('/timesheets', $payload)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warnings', fn ($w) => count($w) === 1 && str_contains($w[0], "#{$existing->id}"));
        $this->assertSame(2, DriverTimesheet::count());

        // Same day, no overlap: no warning.
        $this->actingAs($admin)->postJson('/timesheets/preview', ['started_at' => '14:00', 'finished_at' => '18:00', 'work_date' => '2026-12-09'] + $payload)
            ->assertOk()->assertJsonCount(0, 'warnings');
    }

    public function test_overlap_matches_agency_drivers_by_name(): void
    {
        $partner = $this->makePartner();
        $this->makeTimesheet($partner, null, 480, ['driver_name' => 'Sam Agency', 'work_date' => '2026-12-14']);

        $this->actingAs($this->makeAdmin())->postJson('/timesheets/preview', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'sam agency', 'work_date' => '2026-12-14',
            'started_at' => '08:00', 'finished_at' => '10:00',
        ]))->assertOk()->assertJsonCount(1, 'warnings');
    }

    // ---- f. Bulk catch-up ------------------------------------------------------

    public function test_save_and_add_another_keeps_partner_driver_and_date(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'add_another' => '1',
        ]));

        $response->assertRedirect(route('timesheets.create', [
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-10',
        ]));

        $page = $this->actingAs($admin)->get($response->headers->get('Location'))->assertOk();
        $initial = $page->viewData('initial');
        $this->assertSame((string) $partner->id, $initial['delivery_partner_id']);
        $this->assertSame((string) $driver->id, $initial['driver_id']);
        $this->assertSame('2026-12-10', $initial['work_date']);
        $this->assertNull($initial['started_at']);
    }

    // ---- 3/4. Stale open + in-progress -----------------------------------------

    public function test_stale_open_query_uses_the_configured_threshold(): void
    {
        $partner = $this->makePartner();
        $make = fn (int $hoursAgo, bool $finished = false) => DriverTimesheet::create([
            'delivery_partner_id' => $partner->id, 'driver_name' => "Driver {$hoursAgo}h", 'work_date' => '2026-12-13',
            'started_at' => now()->subHours($hoursAgo), 'finished_at' => $finished ? now() : null,
        ]);

        $stale = $make(15);
        $fresh = $make(13);
        $finished = $make(20, true);
        $notStarted = DriverTimesheet::create(['delivery_partner_id' => $partner->id, 'driver_name' => 'No times', 'work_date' => '2026-12-13']);

        $this->assertSame([$stale->id], DriverTimesheet::staleOpen()->pluck('id')->all());
        $this->assertTrue($stale->isStaleOpen());
        $this->assertFalse($fresh->isStaleOpen());
        $this->assertFalse($finished->isStaleOpen());
        $this->assertFalse($notStarted->isStaleOpen());

        config(['timesheets.stale_open_hours' => 12]);
        $this->assertEqualsCanonicalizing([$stale->id, $fresh->id], DriverTimesheet::staleOpen()->pluck('id')->all());
    }

    public function test_index_shows_stale_badge_filter_and_in_progress_label(): void
    {
        $partner = $this->makePartner();
        $stale = DriverTimesheet::create([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Forgot Clockoff', 'work_date' => '2026-12-13',
            'started_at' => now()->subHours(20),
        ]);
        $this->makeTimesheet($partner, null, 480, ['driver_name' => 'Finished Fine', 'work_date' => '2026-12-12']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get('/timesheets')->assertOk()
            ->assertSee('Open &gt; 14h', false)
            ->assertSee('Minimum (in progress)')
            ->assertSee('Set finish');

        $this->actingAs($admin)->get('/timesheets?open=stale')->assertOk()
            ->assertSee('Forgot Clockoff')->assertDontSee('Finished Fine');

        $this->actingAs($admin)->get("/timesheets/{$stale->id}/edit")->assertOk()->assertSee('Minimum (in progress)');
    }

    public function test_admin_sets_finish_on_a_stale_driver_app_timesheet(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $t = DriverTimesheet::create([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-13',
            'started_at' => Carbon::parse('2026-12-13 06:00', 'Australia/Brisbane')->utc(), 'source' => 'driver_app',
        ]);
        $this->assertTrue($t->isStaleOpen());

        $this->actingAs($this->makeAdmin())->put("/timesheets/{$t->id}", [
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-13',
            'started_at' => '06:00', 'finished_at' => '14:00', 'edit_reason' => 'Forgot to clock off',
        ])->assertSessionHasNoErrors();

        $t->refresh();
        $this->assertFalse($t->isInProgress());
        $this->assertSame(480, $t->worked_minutes);
        $this->assertNull($t->original_finished_at);
        $this->assertSame('Driver: 6:00am–open → Adjusted: 6:00am–2:00pm (Forgot to clock off)', $t->adjustmentSummary());
    }

    public function test_preview_flags_in_progress_when_there_is_no_finish(): void
    {
        $partner = $this->makePartner();

        $this->actingAs($this->makeAdmin())->postJson('/timesheets/preview', $this->entry([
            'delivery_partner_id' => $partner->id, 'finished_at' => null,
        ]))->assertOk()->assertJsonPath('in_progress', true);
    }

    // ---- 1. Contractor assignment ------------------------------------------------

    public function test_admin_assigns_and_clears_contractor_partner(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get('/timesheets/rate-cards')->assertOk()->assertSee('Contractor drivers')->assertSee($driver->name);

        $this->actingAs($admin)->put("/timesheets/contractors/{$driver->id}", ['delivery_partner_id' => $partner->id])->assertSessionHasNoErrors();
        $this->assertTrue($driver->fresh()->isContractor());

        $this->actingAs($admin)->put("/timesheets/contractors/{$driver->id}", ['delivery_partner_id' => ''])->assertSessionHasNoErrors();
        $this->assertFalse($driver->fresh()->isContractor());

        $this->actingAs($admin)->put("/timesheets/contractors/{$admin->id}", ['delivery_partner_id' => $partner->id])->assertSessionHasErrors('delivery_partner_id');
        $this->assertFalse($admin->fresh()->isContractor());

        $this->actingAs($driver)->put("/timesheets/contractors/{$driver->id}", ['delivery_partner_id' => $partner->id])->assertForbidden();
    }

    // ---- Run/job billing with several runs: warn, don't reject -----------------

    public function test_run_billing_with_several_runs_warns_in_preview_and_after_save(): void
    {
        $partner = $this->makePartner(card: ['billing_basis' => 'run']);
        $driver = $this->makeContractor($partner);
        $a = $this->makeRun($driver);
        $b = $this->makeRun($driver);
        $admin = $this->makeAdmin();
        $warning = 'Run billing: each run is normally its own booking with its own minimum.';
        $payload = $this->entry(['delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'run_ids' => [$a->id, $b->id]]);

        $this->actingAs($admin)->postJson('/timesheets/preview', $payload)->assertOk()
            ->assertJsonPath('warnings', [$warning]);

        $this->actingAs($admin)->post('/timesheets', $payload)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warnings', [$warning]);
        $this->assertSame(2, DriverTimesheet::sole()->allocations()->count());

        // One run: no warning.
        $this->actingAs($admin)->postJson('/timesheets/preview', ['run_ids' => [$a->id], 'work_date' => '2026-12-01'] + $payload)
            ->assertOk()->assertJsonCount(0, 'warnings');
    }

    public function test_job_basis_set_on_the_form_also_warns_but_day_basis_does_not(): void
    {
        $partner = $this->makePartner(card: ['billing_basis' => 'day']);
        $driver = $this->makeContractor($partner);
        $runs = [$this->makeRun($driver)->id, $this->makeRun($driver)->id];
        $admin = $this->makeAdmin();
        $payload = $this->entry(['delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'run_ids' => $runs]);

        $this->actingAs($admin)->postJson('/timesheets/preview', $payload)->assertOk()->assertJsonCount(0, 'warnings');
        $this->actingAs($admin)->post('/timesheets', $payload)->assertSessionMissing('warnings');

        $this->actingAs($admin)->postJson('/timesheets/preview', ['billing_basis' => 'job', 'work_date' => '2026-12-01'] + $payload)->assertOk()
            ->assertJsonPath('warnings', ['Job billing: each run is normally its own booking with its own minimum.']);
    }

    public function test_save_and_next_day_keeps_partner_and_driver_and_moves_the_date(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);

        $this->actingAs($this->makeAdmin())->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'next_day' => '1',
        ]))->assertRedirect(route('timesheets.create', [
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-11',
        ]));

        $this->actingAs($this->makeAdmin())->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Paper Agency', 'work_date' => '2026-12-31', 'next_day' => '1',
        ]))->assertSessionHasErrors('work_date'); // future dates are still rejected

        $this->actingAs($this->makeAdmin())->post('/timesheets', $this->entry([
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Paper Agency', 'work_date' => '2026-11-30', 'next_day' => '1',
        ]))->assertRedirect(route('timesheets.create', [
            'delivery_partner_id' => $partner->id, 'driver_name' => 'Paper Agency', 'work_date' => '2026-12-01',
        ]));
    }
}
