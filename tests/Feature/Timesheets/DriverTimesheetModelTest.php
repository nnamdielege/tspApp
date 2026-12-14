<?php

namespace Tests\Feature\Timesheets;

use App\Exceptions\NoActiveRateCardException;
use App\Exceptions\TimesheetLockedException;
use App\Models\DriverTimesheet;
use App\Models\PartnerRateCard;
use Database\Seeders\CargoBearSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

class DriverTimesheetModelTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    public function test_saving_calculates_and_stores_costs(): void
    {
        $partner = $this->makePartner();
        $t = $this->makeTimesheet($partner, $this->makeDriver(), 420);

        $t->refresh();
        $this->assertSame(420, $t->worked_minutes);
        $this->assertSame(420, $t->billable_work_minutes);
        $this->assertSame(120, $t->travel_minutes);
        $this->assertSame(540, $t->total_billable_minutes);
        $this->assertSame(43650, $t->cost_ex_gst_cents);
        $this->assertSame(4365, $t->gst_cents);
        $this->assertSame(48015, $t->cost_inc_gst_cents);
        $this->assertSame('day', $t->billing_basis);
        $this->assertNotNull($t->partner_rate_card_id);
    }

    public function test_break_is_subtracted_before_rounding_and_minimum(): void
    {
        $partner = $this->makePartner();
        // 7h30 elapsed - 30 min break = 7h worked
        $t = $this->makeTimesheet($partner, null, 450, ['break_minutes' => 30]);

        $this->assertSame(420, $t->fresh()->worked_minutes);
        $this->assertSame(43650, $t->fresh()->cost_ex_gst_cents);
    }

    public function test_client_supplied_calculated_values_are_ignored(): void
    {
        $partner = $this->makePartner();
        $t = $this->makeTimesheet($partner, null, 180);
        $t->forceFill(['cost_ex_gst_cents' => 1, 'total_billable_minutes' => 1])->save();

        $this->assertSame(29100, $t->fresh()->cost_ex_gst_cents);
        $this->assertSame(360, $t->fresh()->total_billable_minutes);
    }

    public function test_rate_card_is_snapshotted_so_new_versions_do_not_change_old_timesheets(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-01-01']);
        $t = $this->makeTimesheet($partner, null, 240);
        $oldCard = $t->partner_rate_card_id;

        PartnerRateCard::where('id', $oldCard)->update(['effective_to' => '2026-12-31']);
        $partner->rateCards()->create($this->cargoBearCard(['hourly_rate_cents' => 6000, 'effective_from' => '2027-01-01'])->getAttributes());

        $t->refresh();
        $t->update(['notes' => 'touched']);

        $this->assertSame($oldCard, $t->fresh()->partner_rate_card_id);
        $this->assertSame(29100, $t->fresh()->cost_ex_gst_cents);

        $new = $this->makeTimesheet($partner, null, 240, ['work_date' => '2027-01-05']);
        $this->assertNotSame($oldCard, $new->partner_rate_card_id);
        $this->assertSame(36000, $new->fresh()->cost_ex_gst_cents);
    }

    public function test_missing_rate_card_throws(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2027-06-01']);

        $this->expectException(NoActiveRateCardException::class);
        $this->makeTimesheet($partner, null, 240);
    }

    public function test_approved_timesheet_is_locked_but_can_be_invoiced_or_reverted(): void
    {
        $partner = $this->makePartner();
        $t = $this->makeTimesheet($partner, null, 240);
        $t->forceFill(['status' => 'approved', 'approved_at' => now()])->save();

        try {
            $t->update(['break_minutes' => 60]);
            $this->fail('Locked timesheet was edited');
        } catch (TimesheetLockedException) {
            // expected
        }

        $t->refresh();
        $t->update(['status' => 'invoiced', 'partner_invoice_ref' => 'CB-1001']);
        $this->assertSame('invoiced', $t->fresh()->status);

        $t->forceFill(['status' => 'draft', 'approved_at' => null])->save();
        $t->update(['break_minutes' => 30]);
        $this->assertSame(30, $t->fresh()->break_minutes);
    }

    public function test_allocations_are_recalculated_on_save_and_sum_to_total(): void
    {
        $partner = $this->makePartner();
        $driver = $this->makeDriver();
        $t = $this->makeTimesheet($partner, $driver, 240);

        $runA = $this->makeRun($driver, 1);
        $runB = $this->makeRun($driver, 2);
        $t->attachRun($runA);
        $t->attachRun($runB);
        $t->refresh()->save();

        $amounts = $t->allocations()->orderBy('id')->pluck('allocated_cost_ex_gst_cents')->all();
        $this->assertSame([9700, 19400], $amounts);

        $t->update(['finished_at' => $t->started_at->copy()->addMinutes(420)]);
        $this->assertSame(43650, (int) $t->allocations()->sum('allocated_cost_ex_gst_cents'));
        $this->assertSame([14550, 29100], $t->allocations()->orderBy('id')->pluck('allocated_cost_ex_gst_cents')->all());
    }

    public function test_run_work_date_uses_brisbane_time_not_utc(): void
    {
        $driver = $this->makeDriver();
        // 2026-12-13 15:30 UTC = 2026-12-14 01:30 in Brisbane (UTC+10)
        $run = $this->makeRun($driver);
        $run->forceFill(['created_at' => Carbon::parse('2026-12-13 15:30:00', 'UTC')])->save();

        $this->assertSame('2026-12-14', $run->fresh()->workDate());

        $run->forceFill(['started_at' => Carbon::parse('2026-12-15 13:59:00', 'UTC')])->save();
        $this->assertSame('2026-12-15', $run->fresh()->workDate());

        $run->forceFill(['started_at' => Carbon::parse('2026-12-15 14:00:00', 'UTC')])->save();
        $this->assertSame('2026-12-16', $run->fresh()->workDate());
    }

    public function test_seeder_creates_cargo_bear_card_and_is_idempotent(): void
    {
        $this->seed(CargoBearSeeder::class);
        $this->seed(CargoBearSeeder::class);

        $card = PartnerRateCard::sole();
        $this->assertSame('Cargo Bear', $card->partner->name);
        $this->assertSame(4850, $card->hourly_rate_cents);
        $this->assertSame(240, $card->min_billable_minutes);
        $this->assertSame(60, $card->travel_start_minutes);
        $this->assertSame(60, $card->travel_end_minutes);
        $this->assertFalse($card->travel_counts_toward_minimum);
        $this->assertSame('0.1000', $card->gst_rate);
        $this->assertSame('2026-01-01', $card->effective_from); // config('timesheets.cargo_bear_effective_from')
        $this->assertNull($card->effective_to);
    }

    public function test_soft_delete(): void
    {
        $t = $this->makeTimesheet($this->makePartner(), null, 240);
        $t->delete();

        $this->assertSoftDeleted($t);
        $this->assertSame(0, DriverTimesheet::count());
    }
}
