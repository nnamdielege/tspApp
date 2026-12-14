<?php

namespace Tests\Feature\Timesheets;

use App\Models\DeliveryPartner;
use App\Models\DriverTimesheet;
use App\Models\PartnerRateCard;
use App\Models\RateCardChange;
use App\Services\Timesheets\RateCardEditor;
use Database\Seeders\CargoBearSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\TimesheetFixtures;
use Tests\TestCase;

class RateCardEditingTest extends TestCase
{
    use RefreshDatabase, TimesheetFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 02:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Form payload for a card: dollars and GST percent, as the UI sends them. */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'effective_from' => '2026-01-01',
            'effective_to' => '',
            'hourly_rate' => '48.50',
            'min_billable_minutes' => 240,
            'travel_start_minutes' => 60,
            'travel_end_minutes' => 60,
            'travel_counts_toward_minimum' => '0',
            'rounding_increment_minutes' => 15,
            'rounding_mode' => 'up',
            'gst_percent' => '10',
            'billing_basis' => 'day',
        ], $overrides);
    }

    private function datesOnly(array $overrides = []): array
    {
        return array_intersect_key($this->form($overrides), array_flip(['effective_from', 'effective_to']));
    }

    /** Cargo Bear with two cards: 2026-01-01..2026-06-30 and 2026-07-01..open. */
    private function partnerWithTwoCards(): array
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-01-01', 'effective_to' => '2026-06-30', 'hourly_rate_cents' => 4500]);
        $partner->rateCards()->create($this->cargoBearCard(['effective_from' => '2026-07-01'])->getAttributes());

        return [
            $partner,
            PartnerRateCard::where('effective_from', '2026-01-01')->sole(),
            PartnerRateCard::where('effective_from', '2026-07-01')->sole(),
        ];
    }

    // ---- Dates ---------------------------------------------------------------

    public function test_edit_page_renders_with_history_and_links(): void
    {
        [, $old] = $this->partnerWithTwoCards();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get('/timesheets/rate-cards')->assertOk()
            ->assertSee(route('timesheets.rate-cards.edit', $old))
            ->assertSee('Add historical card');
        $this->actingAs($admin)->get("/timesheets/rate-cards/{$old->id}/edit")->assertOk()
            ->assertSee('Change history')->assertSee('value="45.00"', false);
    }

    public function test_overlapping_dates_are_rejected_when_editing(): void
    {
        [, $old, $current] = $this->partnerWithTwoCards();

        $this->actingAs($this->makeAdmin())->put("/timesheets/rate-cards/{$old->id}", $this->datesOnly([
            'effective_from' => '2026-01-01', 'effective_to' => '2026-07-15',
        ]))->assertSessionHasErrors(['effective_from' => "These dates overlap card #{$current->id} (1 Jul 2026 to open-ended). Cards for the same partner cannot overlap."]);

        // Making the old card open-ended overlaps too.
        $this->actingAs($this->makeAdmin())->put("/timesheets/rate-cards/{$old->id}", $this->datesOnly(['effective_to' => '']))
            ->assertSessionHasErrors('effective_from');

        $this->assertSame('2026-06-30', $old->fresh()->effective_to);
        $this->assertSame(0, RateCardChange::count());
    }

    public function test_overlapping_dates_are_rejected_when_adding_a_historical_card(): void
    {
        [$partner] = $this->partnerWithTwoCards();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post("/timesheets/partners/{$partner->id}/rate-cards/historical", $this->form([
            'effective_from' => '2025-07-01', 'effective_to' => '2026-01-01',
        ]))->assertSessionHasErrors('effective_from');

        $this->actingAs($admin)->post("/timesheets/partners/{$partner->id}/rate-cards/historical", $this->form([
            'effective_from' => '2025-07-01', 'effective_to' => '',
        ]))->assertSessionHasErrors(['effective_to' => 'A historical card needs an end date.']);

        $this->assertSame(2, PartnerRateCard::count());
    }

    public function test_historical_card_before_existing_cards(): void
    {
        [$partner] = $this->partnerWithTwoCards();

        $this->actingAs($this->makeAdmin())->post("/timesheets/partners/{$partner->id}/rate-cards/historical", $this->form([
            'effective_from' => '2025-07-01', 'effective_to' => '2025-12-31', 'hourly_rate' => '42.00',
        ]))->assertSessionHasNoErrors();

        $card = PartnerRateCard::where('effective_from', '2025-07-01')->sole();
        $this->assertSame(4200, $card->hourly_rate_cents);
        $this->assertSame('2025-12-31', $card->effective_to);
        $this->assertSame($card->id, PartnerRateCard::activeFor($partner->id, '2025-11-10')->id);
        // Creation is audited field by field.
        $this->assertSame('4200', $card->changes()->where('field', 'hourly_rate_cents')->value('new_value'));
        $this->assertSame(11, $card->changes()->count());
    }

    public function test_end_before_start_is_rejected(): void
    {
        [, $old] = $this->partnerWithTwoCards();

        $this->actingAs($this->makeAdmin())->put("/timesheets/rate-cards/{$old->id}", $this->datesOnly([
            'effective_from' => '2026-03-01', 'effective_to' => '2026-02-01',
        ]))->assertSessionHasErrors(['effective_to' => 'The end date must be on or after the start date.']);
    }

    public function test_dates_cannot_exclude_a_timesheet_using_the_card(): void
    {
        [$partner, $old] = $this->partnerWithTwoCards();
        $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-03-04']);
        $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-05-20']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->put("/timesheets/rate-cards/{$old->id}", $this->datesOnly([
            'effective_from' => '2026-03-10', 'effective_to' => '2026-06-30',
        ]))->assertSessionHasErrors(['effective_from' => 'The start date cannot be after 4 Mar 2026: timesheets using this card start on that date.']);

        $this->actingAs($admin)->put("/timesheets/rate-cards/{$old->id}", $this->datesOnly([
            'effective_from' => '2026-01-01', 'effective_to' => '2026-05-01',
        ]))->assertSessionHasErrors(['effective_to' => 'The end date cannot be before 20 May 2026: timesheets using this card run until that date.']);

        // Moving within the bounds is fine, even though the card is used.
        $this->actingAs($admin)->put("/timesheets/rate-cards/{$old->id}", $this->datesOnly([
            'effective_from' => '2026-02-01', 'effective_to' => '2026-06-30',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('2026-02-01', $old->fresh()->effective_from);
    }

    public function test_new_version_cannot_cut_off_timesheets_on_the_current_card(): void
    {
        $partner = $this->makePartner(card: ['effective_from' => '2026-01-01']);
        $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-12-10']);

        $this->actingAs($this->makeAdmin())->post("/timesheets/partners/{$partner->id}/rate-cards", $this->form([
            'effective_from' => '2026-12-01',
        ]))->assertSessionHasErrors('effective_from');

        $this->assertSame(1, PartnerRateCard::count());
        $this->assertNull(PartnerRateCard::sole()->effective_to);
    }

    // ---- Rates ---------------------------------------------------------------

    public function test_rates_on_an_unused_card_are_editable_in_dollars(): void
    {
        [, , $current] = $this->partnerWithTwoCards();

        $this->actingAs($this->makeAdmin())->put("/timesheets/rate-cards/{$current->id}", $this->form([
            'effective_from' => '2026-07-01', 'hourly_rate' => '52.25', 'gst_percent' => '10', 'travel_counts_toward_minimum' => '1',
        ]))->assertSessionHasNoErrors();

        $current->refresh();
        $this->assertSame(5225, $current->hourly_rate_cents);
        $this->assertTrue($current->travel_counts_toward_minimum);
    }

    public function test_rates_on_a_card_used_by_an_approved_timesheet_are_rejected(): void
    {
        [$partner, , $current] = $this->partnerWithTwoCards();
        $approved = $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-12-01']);
        $approved->forceFill(['status' => 'approved'])->save();
        $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-12-02']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get("/timesheets/rate-cards/{$current->id}/edit")->assertOk()
            ->assertSee('Used by 2 timesheets — create a new version to change rates.');

        $this->actingAs($admin)->put("/timesheets/rate-cards/{$current->id}", $this->form([
            'effective_from' => '2026-07-01', 'hourly_rate' => '60.00', 'recalculate' => '1',
        ]))->assertSessionHasErrors(['rates' => 'Used by 2 timesheets — create a new version to change rates. (1 is approved or invoiced.)']);

        $this->assertSame(4850, $current->fresh()->hourly_rate_cents);
        $this->assertSame(29100, $approved->fresh()->cost_ex_gst_cents);
        $this->assertSame(0, RateCardChange::count());
    }

    public function test_rates_on_a_card_with_only_drafts_need_recalculate_and_update_costs(): void
    {
        [$partner, , $current] = $this->partnerWithTwoCards();
        $driver = $this->makeContractor($partner);
        $draft = $this->makeTimesheet($partner, $driver, 240, ['work_date' => '2026-12-01']);
        $draft->attachRun($this->makeRun($driver, 2));
        $draft->save();
        $submitted = $this->makeTimesheet($partner, null, 420, ['work_date' => '2026-12-02', 'status' => 'submitted']);
        $admin = $this->makeAdmin();
        $payload = $this->form(['effective_from' => '2026-07-01', 'hourly_rate' => '60.00']);

        $this->actingAs($admin)->get("/timesheets/rate-cards/{$current->id}/edit")->assertOk()
            ->assertSee('Recalculate 2 draft/submitted timesheets');

        $this->actingAs($admin)->put("/timesheets/rate-cards/{$current->id}", $payload)
            ->assertSessionHasErrors(['recalculate' => 'Tick "Recalculate 2 draft/submitted timesheets" to change the rates on a card in use.']);
        $this->assertSame(29100, $draft->fresh()->cost_ex_gst_cents);

        $this->actingAs($admin)->put("/timesheets/rate-cards/{$current->id}", ['recalculate' => '1'] + $payload)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Rate card updated. Recalculated 2 draft/submitted timesheets.');

        $this->assertSame(36000, $draft->fresh()->cost_ex_gst_cents); // 6h × $60
        $this->assertSame(3600, $draft->fresh()->gst_cents);
        $this->assertSame(36000, (int) $draft->allocations()->sum('allocated_cost_ex_gst_cents'));
        $this->assertSame(54000, $submitted->fresh()->cost_ex_gst_cents); // 9h × $60
        $this->assertSame('submitted', $submitted->fresh()->status);
    }

    public function test_recalculate_never_touches_approved_or_invoiced_timesheets(): void
    {
        [$partner, , $current] = $this->partnerWithTwoCards();
        $draft = $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-12-01']);
        $approved = $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-12-02']);
        $approved->forceFill(['status' => 'approved'])->save();
        $invoiced = $this->makeTimesheet($partner, null, 240, ['work_date' => '2026-12-03']);
        $invoiced->forceFill(['status' => 'approved'])->save();
        $invoiced->forceFill(['status' => 'invoiced'])->save();
        $approvedUpdatedAt = $approved->fresh()->updated_at;

        PartnerRateCard::whereKey($current->id)->update(['hourly_rate_cents' => 6000]);
        Carbon::setTestNow(now()->addHour());

        $this->assertSame(1, app(RateCardEditor::class)->recalculate($current->fresh()));

        $this->assertSame(36000, $draft->fresh()->cost_ex_gst_cents);
        $this->assertSame(29100, $approved->fresh()->cost_ex_gst_cents);
        $this->assertSame(29100, $invoiced->fresh()->cost_ex_gst_cents);
        $this->assertEquals($approvedUpdatedAt, $approved->fresh()->updated_at);
    }

    // ---- Audit -----------------------------------------------------------------

    public function test_every_date_and_rate_change_is_audited(): void
    {
        [$partner, $old, $current] = $this->partnerWithTwoCards();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->put("/timesheets/rate-cards/{$current->id}", $this->form([
            'effective_from' => '2026-07-02', 'hourly_rate' => '50.00', 'gst_percent' => '10', 'rounding_mode' => 'nearest',
        ]))->assertSessionHasNoErrors();

        $rows = RateCardChange::where('rate_card_id', $current->id)->orderBy('field')->get(['field', 'old_value', 'new_value', 'user_id']);
        $this->assertSame([
            ['field' => 'effective_from', 'old_value' => '2026-07-01', 'new_value' => '2026-07-02'],
            ['field' => 'hourly_rate_cents', 'old_value' => '4850', 'new_value' => '5000'],
            ['field' => 'rounding_mode', 'old_value' => 'up', 'new_value' => 'nearest'],
        ], $rows->map->only(['field', 'old_value', 'new_value'])->all());
        $this->assertSame([$admin->id], $rows->pluck('user_id')->unique()->values()->all());

        // Unchanged values log nothing; the history shows on the edit page.
        $this->actingAs($admin)->put("/timesheets/rate-cards/{$current->id}", $this->form([
            'effective_from' => '2026-07-02', 'hourly_rate' => '50.00', 'rounding_mode' => 'nearest',
        ]))->assertSessionHas('success', 'No changes.');
        $this->assertSame(3, RateCardChange::where('rate_card_id', $current->id)->count());

        $this->actingAs($admin)->get("/timesheets/rate-cards/{$current->id}/edit")->assertOk()
            ->assertSee('hourly rate cents')->assertSee('4850')->assertSee('5000')->assertSee($admin->name);

        // A new version logs the closing of the previous card and the new card.
        $this->actingAs($admin)->post("/timesheets/partners/{$partner->id}/rate-cards", $this->form(['effective_from' => '2027-01-01']))
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-12-31', RateCardChange::where('rate_card_id', $current->id)->where('field', 'effective_to')->value('new_value'));
        $newCard = PartnerRateCard::where('effective_from', '2027-01-01')->sole();
        $this->assertSame(11, $newCard->changes()->count());
    }

    // ---- Missing card ------------------------------------------------------------

    public function test_missing_rate_card_error_links_to_rate_cards(): void
    {
        [$partner] = $this->partnerWithTwoCards();
        $admin = $this->makeAdmin();
        $url = route('timesheets.rate-cards.index').'#partner-'.$partner->id;
        $payload = ['delivery_partner_id' => $partner->id, 'driver_name' => 'Agency', 'work_date' => '2025-11-10', 'started_at' => '06:00', 'finished_at' => '12:00'];

        $this->actingAs($admin)->from('/timesheets/create')->post('/timesheets', $payload)
            ->assertRedirect('/timesheets/create')
            ->assertSessionHasErrors(['work_date' => 'No Cargo Bear rate card covers 10 Nov 2025 — edit rate cards']);

        $this->actingAs($admin)->get('/timesheets/create')->assertOk()
            ->assertSee('No Cargo Bear rate card covers 10 Nov 2025 — <a href="'.$url.'" class="underline font-medium">edit rate cards</a>', false);

        $this->actingAs($admin)->postJson('/timesheets/preview', $payload)->assertStatus(422)
            ->assertJsonPath('message', 'No Cargo Bear rate card covers 10 Nov 2025 — edit rate cards')
            ->assertJsonPath('rate_cards_url', $url);
    }

    // ---- Seeder --------------------------------------------------------------------

    public function test_seeder_uses_configured_date_and_never_changes_an_existing_card(): void
    {
        config(['timesheets.cargo_bear_effective_from' => '2025-07-01']);
        $this->seed(CargoBearSeeder::class);
        $card = PartnerRateCard::sole();
        $this->assertSame('2025-07-01', $card->effective_from);

        $card->forceFill(['hourly_rate_cents' => 5000])->save();
        config(['timesheets.cargo_bear_effective_from' => '2026-03-01']);
        $this->seed(CargoBearSeeder::class);

        $this->assertSame(1, PartnerRateCard::count());
        $this->assertSame('2025-07-01', $card->fresh()->effective_from);
        $this->assertSame(5000, $card->fresh()->hourly_rate_cents);
        $this->assertSame(1, DeliveryPartner::count());
    }

    // ---- Access --------------------------------------------------------------------

    public function test_drivers_get_403_on_every_timesheet_route(): void
    {
        [$partner, $card] = $this->partnerWithTwoCards();
        $driver = $this->makeContractor($partner);
        $timesheet = $this->makeTimesheet($partner, $driver, 240, ['work_date' => '2026-03-01']);
        $params = ['timesheet' => $timesheet->id, 'partner' => $partner->id, 'rateCard' => $card->id, 'user' => $driver->id];

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'timesheets.')) {
                continue;
            }
            $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $params[$m[1]], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->actingAs($driver)->json($method, $uri, [])->assertForbidden();
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(24, $checked);
        $this->assertSame(2, PartnerRateCard::count());
        $this->assertSame(0, RateCardChange::count());
    }
}
