<?php

namespace App\Http\Controllers\Timesheets;

use App\Http\Controllers\Controller;
use App\Models\DeliveryPartner;
use App\Models\PartnerRateCard;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Delivery partners and their versioned rate cards. A card referenced by any
 * timesheet is never edited: a new version is created, which closes the
 * previous open-ended card the day before it takes effect.
 */
class RateCardController extends Controller
{
    /** Roles that may be linked to a delivery partner. */
    private const CONTRACTOR_ROLES = ['driver', 'employee'];

    public function index()
    {
        $partners = DeliveryPartner::with(['rateCards' => fn ($q) => $q->withCount(['timesheets' => fn ($t) => $t->withTrashed()])])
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

    /** Create a new rate card version. */
    public function store(Request $request, DeliveryPartner $partner): RedirectResponse
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($partner, $data) {
            $current = $partner->rateCards()->whereNull('effective_to')->first();

            if ($current) {
                if ($current->effective_from >= $data['effective_from']) {
                    throw ValidationException::withMessages([
                        'effective_from' => "The new version must start after the current card ({$current->effective_from}).",
                    ]);
                }
                $current->update([
                    'effective_to' => Carbon::parse($data['effective_from'])->subDay()->toDateString(),
                ]);
            }

            $partner->rateCards()->create($data + ['effective_to' => null]);
        });

        return back()->with('success', 'New rate card version created.');
    }

    /** Edit a card in place: only allowed while no timesheet references it. */
    public function update(Request $request, PartnerRateCard $rateCard): RedirectResponse
    {
        if ($rateCard->isReferenced()) {
            return back()->withErrors([
                'rate_card' => 'This rate card is used by timesheets and cannot be edited. Create a new version instead.',
            ]);
        }

        $rateCard->update($this->validated($request));

        return back()->with('success', 'Rate card updated.');
    }

    private function validated(Request $request): array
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
            'effective_from' => ['required', 'date_format:Y-m-d'],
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
            'effective_from' => $data['effective_from'],
        ];
    }
}
