<?php

namespace Tests\Feature\Timesheets;

use App\Models\DriverTimesheet;
use App\Models\PartnerRateCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

class TimesheetWebTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    public function test_admin_pages_render(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        $t = $this->makeTimesheet($partner, $driver, 240);
        $t->attachRun($this->makeRun($driver, 3));
        $t->save();
        $t->forceFill(['status' => 'approved'])->save();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get('/timesheets')->assertOk()->assertSee('$291.00')->assertSee('$320.10');
        $this->actingAs($admin)->get('/timesheets/create')->assertOk()->assertSee('Cost breakdown')->assertSee('Runs covered');
        $this->actingAs($admin)->get("/timesheets/{$t->id}/edit")->assertOk()->assertSee('locked');
        $this->actingAs($admin)->get('/timesheets/calculator')->assertOk()->assertSee('Cargo Bear');
        $this->actingAs($admin)->get('/timesheets/rate-cards')->assertOk()->assertSee('Cargo Bear');
        $this->actingAs($admin)->get('/timesheets/reports?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertSee('$97.00'); // 29100 / 3 stops per drop
    }

    public function test_drivers_cannot_use_admin_timesheet_pages(): void
    {
        $driver = $this->makeDriver();
        $this->makePartner();

        foreach (['/timesheets', '/timesheets/create', '/timesheets/calculator', '/timesheets/reports', '/timesheets/rate-cards', '/timesheets/export'] as $url) {
            $this->actingAs($driver)->get($url)->assertForbidden();
        }
        $this->actingAs($driver)->postJson('/timesheets/preview', [])->assertForbidden();
    }

    public function test_preview_uses_the_server_calculator(): void
    {
        $partner = $this->makePartner();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/timesheets/preview', [
            'delivery_partner_id' => $partner->id,
            'work_date' => '2026-12-14',
            'started_at' => '2026-12-14T07:00',
            'finished_at' => '2026-12-14T11:07',
        ])->assertOk()
            ->assertJsonPath('breakdown.raw_worked_minutes', 247)
            ->assertJsonPath('breakdown.worked_minutes', 255)
            ->assertJsonPath('breakdown.total_billable_minutes', 375)
            ->assertJsonPath('breakdown.cost_ex_gst_cents', 30313);

        $card = PartnerRateCard::sole();
        $this->actingAs($admin)->postJson('/timesheets/preview', [
            'partner_rate_card_id' => $card->id,
            'worked_minutes' => 420,
        ])->assertOk()
            ->assertJsonPath('breakdown.cost_ex_gst_cents', 43650)
            ->assertJsonPath('breakdown.gst_cents', 4365)
            ->assertJsonPath('breakdown.cost_inc_gst_cents', 48015);
    }

    public function test_preview_reports_missing_rate_card_and_splits_allocations(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-12-01']);
        $driver = $this->makeDriver();
        $a = $this->makeRun($driver, 1);
        $b = $this->makeRun($driver, 2);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/timesheets/preview', [
            'delivery_partner_id' => $partner->id, 'work_date' => '2026-11-30', 'worked_minutes' => 0,
        ])->assertStatus(422);

        $this->actingAs($admin)->postJson('/timesheets/preview', [
            'delivery_partner_id' => $partner->id, 'work_date' => '2026-12-14', 'worked_minutes' => 0,
            'run_ids' => [$a->id, $b->id],
        ])->assertOk()
            ->assertJsonPath('allocation_method', 'stops')
            ->assertJsonPath('allocations.0.cost_ex_gst_cents', 9700)
            ->assertJsonPath('allocations.1.cost_ex_gst_cents', 19400)
            ->assertJsonPath('allocations.1.cost_per_drop_cents', 9700);
    }

    public function test_store_converts_local_times_ignores_client_costs_and_links_runs(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeContractor($partner);
        $a = $this->makeRun($driver, 1);
        $b = $this->makeRun($driver, 5);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post('/timesheets', [
            'delivery_partner_id' => $partner->id,
            'driver_id' => $driver->id,
            'work_date' => '2026-12-14',
            'started_at' => '2026-12-14T06:00',
            'finished_at' => '2026-12-14T13:30',
            'break_minutes' => 30,
            'run_ids' => [$a->id, $b->id],
            'run_minutes' => [$a->id => 60, $b->id => 300],
            'cost_ex_gst_cents' => 1,
            'status' => 'invoiced',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $t = DriverTimesheet::sole();
        $this->assertSame('draft', $t->status);
        $this->assertSame('manual', $t->source);
        $this->assertSame('2026-12-13 20:00:00', $t->getRawOriginal('started_at'), 'stored in UTC');
        $this->assertSame(420, $t->worked_minutes);
        $this->assertSame(43650, $t->cost_ex_gst_cents);
        $this->assertSame([7275, 36375], $t->allocations()->orderBy('allocated_minutes')->pluck('allocated_cost_ex_gst_cents')->all());
    }

    public function test_agency_driver_requires_a_name(): void
    {
        $partner = $this->makePartner();

        $this->actingAs($this->makeAdmin())->post('/timesheets', [
            'delivery_partner_id' => $partner->id, 'work_date' => '2026-12-14',
        ])->assertSessionHasErrors('driver_name');
    }

    public function test_update_resyncs_runs_and_locked_timesheets_cannot_be_updated(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        $a = $this->makeRun($driver, 2);
        $b = $this->makeRun($driver, 2);
        $t = $this->makeTimesheet($partner, $driver, 240);
        $t->attachRun($a);
        $admin = $this->makeAdmin();

        $payload = [
            'delivery_partner_id' => $partner->id, 'driver_id' => $driver->id, 'work_date' => '2026-12-14',
            'started_at' => '2026-12-14T07:00', 'finished_at' => '2026-12-14T11:00', 'run_ids' => [$b->id],
        ];
        $this->actingAs($admin)->put("/timesheets/{$t->id}", $payload)->assertRedirect();
        $this->assertSame([$b->id], $t->allocations()->pluck('allocatable_id')->all());
        $this->assertSame(29100, (int) $t->allocations()->sum('allocated_cost_ex_gst_cents'));

        $this->actingAs($admin)->post("/timesheets/{$t->id}/approve")->assertRedirect();
        $t->refresh();
        $this->assertSame('approved', $t->status);
        $this->assertSame($admin->id, $t->approved_by);

        $this->actingAs($admin)->put("/timesheets/{$t->id}", ['break_minutes' => 60] + $payload)->assertForbidden();
        $this->actingAs($admin)->delete("/timesheets/{$t->id}")->assertForbidden();

        $this->actingAs($admin)->post("/timesheets/{$t->id}/invoiced", ['partner_invoice_ref' => 'CB-42'])->assertRedirect();
        $this->assertSame('invoiced', $t->fresh()->status);
        $this->assertSame('CB-42', $t->fresh()->partner_invoice_ref);

        $this->actingAs($admin)->post("/timesheets/{$t->id}/revert")->assertRedirect();
        $this->assertSame('draft', $t->fresh()->status);
        $this->assertNull($t->fresh()->approved_by);
        $this->actingAs($admin)->put("/timesheets/{$t->id}", ['break_minutes' => 60] + $payload)->assertRedirect();
    }

    public function test_runs_endpoint_lists_work_date_and_previous_day_in_brisbane_time(): void
    {
        $driver = $this->makeDriver();
        $make = function (string $utcCreated, ?string $utcStarted = null) use ($driver) {
            $run = $this->makeRun($driver);
            $run->forceFill(['created_at' => Carbon::parse($utcCreated, 'UTC'), 'started_at' => $utcStarted ? Carbon::parse($utcStarted, 'UTC') : null])->save();

            return $run;
        };

        $sameDay = $make('2026-12-13 15:00:00');                    // 14th 01:00 Brisbane
        $prevDay = $make('2026-12-12 20:00:00');                    // 13th 06:00 Brisbane
        $tooOld = $make('2026-12-12 13:59:00');                     // 12th 23:59 Brisbane
        $startedToday = $make('2026-12-10 00:00:00', '2026-12-14 02:00:00'); // created long ago, started 14th 12:00
        $nextDay = $make('2026-12-14 14:00:00');                    // 15th 00:00 Brisbane
        $otherDriver = $this->makeRun($this->makeDriver());

        $runs = $this->actingAs($this->makeAdmin())
            ->getJson("/timesheets/runs?driver_id={$driver->id}&work_date=2026-12-14")
            ->assertOk()->json('runs');

        $byId = collect($runs)->keyBy('id');
        $this->assertEqualsCanonicalizing([$sameDay->id, $prevDay->id, $startedToday->id], $byId->keys()->all());
        $this->assertSame('2026-12-14', $byId[$sameDay->id]['work_date']);
        $this->assertSame('2026-12-13', $byId[$prevDay->id]['work_date']);
        $this->assertSame('2026-12-14', $byId[$startedToday->id]['work_date']);
    }

    public function test_csv_export_defaults_to_approved(): void
    {
        $partner = $this->makePartner();
        $approved = $this->makeTimesheet($partner, $this->makeDriver(), 420);
        $approved->forceFill(['status' => 'approved'])->save();
        $this->makeTimesheet($partner, null, 240, ['driver_name' => 'Draft Only']);

        $response = $this->actingAs($this->makeAdmin())->get('/timesheets/export');
        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('timesheet_id,partner,work_date', $csv);
        $this->assertStringContainsString('436.50', $csv);
        $this->assertStringContainsString('480.15', $csv);
        $this->assertStringNotContainsString('Draft Only', $csv);
    }

    public function test_new_rate_card_version_closes_the_previous_one(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-01-01']);
        $old = PartnerRateCard::sole();
        $admin = $this->makeAdmin();

        $fields = [
            'hourly_rate' => '52.00', 'min_billable_minutes' => 240, 'travel_start_minutes' => 60,
            'travel_end_minutes' => 60, 'rounding_increment_minutes' => 15, 'rounding_mode' => 'up',
            'gst_percent' => 10, 'billing_basis' => 'day',
        ];

        $this->actingAs($admin)->post("/timesheets/partners/{$partner->id}/rate-cards", $fields + ['effective_from' => '2025-06-01'])
            ->assertSessionHasErrors('effective_from');

        $this->actingAs($admin)->post("/timesheets/partners/{$partner->id}/rate-cards", $fields + ['effective_from' => '2027-01-01'])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-12-31', $old->fresh()->effective_to);
        $new = PartnerRateCard::where('effective_from', '2027-01-01')->sole();
        $this->assertSame(5200, $new->hourly_rate_cents);
        $this->assertSame('0.1000', $new->gst_rate);
        $this->assertSame($old->id, PartnerRateCard::activeFor($partner->id, '2026-12-31')->id);
        $this->assertSame($new->id, PartnerRateCard::activeFor($partner->id, '2027-01-01')->id);
    }

    public function test_rates_on_a_used_card_need_recalculation(): void
    {
        $partner = $this->makePartner();
        $card = PartnerRateCard::sole();
        $admin = $this->makeAdmin();
        $fields = [
            'hourly_rate' => '99.00', 'min_billable_minutes' => 240, 'travel_start_minutes' => 60,
            'travel_end_minutes' => 60, 'rounding_increment_minutes' => 15, 'rounding_mode' => 'up',
            'gst_percent' => 10, 'billing_basis' => 'day', 'effective_from' => '2026-01-01',
        ];

        // Unreferenced: editable.
        $this->actingAs($admin)->put("/timesheets/rate-cards/{$card->id}", $fields)->assertSessionHasNoErrors();
        $this->assertSame(9900, $card->fresh()->hourly_rate_cents);

        $this->makeTimesheet($partner, null, 240);

        // Used by a draft: rates only change together with recalculation.
        $this->actingAs($admin)->put("/timesheets/rate-cards/{$card->id}", ['hourly_rate' => '10.00'] + $fields)
            ->assertSessionHasErrors('recalculate');
        $this->assertSame(9900, $card->fresh()->hourly_rate_cents);
    }
}
