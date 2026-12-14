<?php

namespace App\Http\Controllers\Timesheets;

use App\Http\Controllers\Controller;
use App\Models\DeliveryPartner;
use App\Models\PartnerRateCard;
use App\Models\User;
use App\Services\Timesheets\RateCardEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Delivery partners and their versioned rate cards. Every date/rate change
 * goes through RateCardEditor (overlap and usage rules, recalculation, audit).
 */
class RateCardController extends Controller
{
    /** Roles that may be linked to a delivery partner. */
    private const CONTRACTOR_ROLES = ['driver', 'employee'];

    public function __construct(private RateCardEditor $editor)
    {
    }

    public function index()
    {
        $partners = DeliveryPartner::with(['rateCards' => fn ($q) => $q->withCount('timesheets')])
            ->orderBy('name')->get();

        $today = now(config('timesheets.timezone'))->toDateString();

        $drivers = User::whereIn('role', self::CONTRACTOR_ROLES)->orderBy('name')->get(['id', 'name', 'email', 'role', 'delivery_partner_id']);

        return view('timesheets.rate-cards', compact('partners', 'today', 'drivers'));
    }

    /** Make a driver/employee a contractor of a partner (or clear it: in-house). */
    public function assignContractor(Request $request, User $user): RedirectResponse
    {
        if (! in_array($user->role, self::CONTRACTOR_ROLES, true)) {
            return back()->withErrors(['delivery_partner_id' => 'Only driver or employee accounts can be contractor drivers.']);
        }

        $data = $request->validate([
            'delivery_partner_id' => ['nullable', 'integer', Rule::exists('delivery_partners', 'id')],
        ]);

        $user->forceFill(['delivery_partner_id' => $data['delivery_partner_id'] ?? null])->save();

        return back()->with('success', $user->delivery_partner_id
            ? "{$user->name} is now a contractor driver."
            : "{$user->name} is now an in-house driver.");
    }

    public function storePartner(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('delivery_partners', 'name')],
            'abn' => ['nullable', 'string', 'max:20'],
            'contact_email' => ['nullable', 'email', 'max:255'],
        ]);

        DeliveryPartner::create($data + ['is_active' => true]);

        return back()->with('success', 'Delivery partner added. Add a rate card before booking timesheets.');
    }

    public function updatePartner(Request $request, DeliveryPartner $partner): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('delivery_partners', 'name')->ignore($partner->id)],
            'abn' => ['nullable', 'string', 'max:20'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $partner->update($data + ['is_active' => $request->boolean('is_active')]);

        return back()->with('success', 'Delivery partner updated.');
    }

    /** Create a new open-ended rate card version (closes the current one). */
    public function store(Request $request, DeliveryPartner $partner): RedirectResponse
    {
        $this->editor->createVersion($partner, $this->validatedDates($request, false) + $this->validatedRates($request), $request->user());

        return back()->with('success', 'New rate card version created.');
    }

    public function createHistorical(DeliveryPartner $partner)
    {
        $template = $partner->rateCards()->orderBy('effective_from')->first();
        $card = new PartnerRateCard($template ? $template->only(RateCardEditor::RATE_FIELDS) : []);
        $card->delivery_partner_id = $partner->id;
        $card->setRelation('partner', $partner);

        return view('timesheets.rate-card-edit', [
            'card' => $card,
            'partner' => $partner,
            'usage' => ['total' => 0, 'locked' => 0, 'recalculable' => 0],
            'ratesEditable' => true,
            'siblings' => $partner->rateCards()->orderBy('effective_from')->get(),
            'history' => collect(),
        ]);
    }

    /** A card with a closed date range for a past period, before or between existing cards. */
    public function storeHistorical(Request $request, DeliveryPartner $partner): RedirectResponse
    {
        $card = $this->editor->createHistorical($partner, $this->validatedDates($request, true) + $this->validatedRates($request), $request->user());

        return redirect()->route('timesheets.rate-cards.edit', $card)->with('success', 'Historical rate card created.');
    }

    public function edit(PartnerRateCard $rateCard)
    {
        $usage = $this->editor->usage($rateCard);

        return view('timesheets.rate-card-edit', [
            'card' => $rateCard->load('partner'),
            'partner' => $rateCard->partner,
            'usage' => $usage,
            // Rates: unused card, or every timesheet using it is still draft/submitted.
            'ratesEditable' => $usage['locked'] === 0,
            'siblings' => $rateCard->partner->rateCards()->orderBy('effective_from')->get(),
            'history' => $rateCard->changes()->with('user')->latest('id')->get(),
        ]);
    }

    /**
     * Edit dates (any card, within the overlap/usage rules) and rates (unused
     * card, or used only by draft/submitted timesheets with recalculation).
     * Rate inputs are disabled, so not submitted, when they are read-only.
     */
    public function update(Request $request, PartnerRateCard $rateCard): RedirectResponse
    {
        $dates = $this->validatedDates($request, false);
        $rates = $request->has('hourly_rate') ? $this->validatedRates($request) : null;

        $result = $this->editor->update($rateCard, $dates, $rates, $request->boolean('recalculate'), $request->user());

        $message = $result['changed'] === 0 ? 'No changes.' : 'Rate card updated.';
        if ($result['recalculated'] > 0) {
            $message .= " Recalculated {$result['recalculated']} draft/submitted ".($result['recalculated'] === 1 ? 'timesheet.' : 'timesheets.');
        }

        return redirect()->route('timesheets.rate-cards.edit', $rateCard)->with('success', $message);
    }

    /** @return array{effective_from: string, effective_to: ?string} */
    private function validatedDates(Request $request, bool $toRequired): array
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => [$toRequired ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ], [
            'effective_to.after_or_equal' => 'The end date must be on or after the start date.',
            'effective_to.required' => 'A historical card needs an end date.',
        ]);

        return ['effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null];
    }

    /** Hourly rate is entered in dollars and stored in cents; GST as a percentage. */
    private function validatedRates(Request $request): array
    {
        $data = $request->validate([
            'hourly_rate' => ['required', 'numeric', 'min:0', 'max:10000'],
            'min_billable_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'travel_start_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'travel_end_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'travel_counts_toward_minimum' => ['nullable', 'boolean'],
            'rounding_increment_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'rounding_mode' => ['required', Rule::in(['up', 'nearest'])],
            'gst_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'billing_basis' => ['required', Rule::in(['job', 'run', 'day'])],
        ]);

        return [
            'hourly_rate_cents' => (int) round($data['hourly_rate'] * 100),
            'min_billable_minutes' => (int) $data['min_billable_minutes'],
            'travel_start_minutes' => (int) $data['travel_start_minutes'],
            'travel_end_minutes' => (int) $data['travel_end_minutes'],
            'travel_counts_toward_minimum' => $request->boolean('travel_counts_toward_minimum'),
            'rounding_increment_minutes' => (int) $data['rounding_increment_minutes'],
            'rounding_mode' => $data['rounding_mode'],
            'gst_rate' => number_format($data['gst_percent'] / 100, 4, '.', ''),
            'billing_basis' => $data['billing_basis'],
        ];
    }
}
