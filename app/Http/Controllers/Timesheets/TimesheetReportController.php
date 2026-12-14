<?php

namespace App\Http\Controllers\Timesheets;

use App\Http\Controllers\Controller;
use App\Models\DeliveryPartner;
use App\Models\DriverTimesheet;
use App\Models\DriverTimesheetAllocation;
use App\Models\OptimalPath;
use App\Models\PartnerRateCard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class TimesheetReportController extends Controller
{
    public function index(Request $request)
    {
        $tz = config('timesheets.timezone');
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'partner_id' => ['nullable', 'integer'],
            'scope' => ['nullable', Rule::in(['approved', 'all'])],
        ]);

        $filters = [
            'from' => $data['from'] ?? now($tz)->startOfMonth()->toDateString(),
            'to' => $data['to'] ?? now($tz)->toDateString(),
            'partner_id' => $data['partner_id'] ?? null,
            'scope' => $data['scope'] ?? 'approved',
        ];

        $timesheets = DriverTimesheet::query()
            ->whereBetween('work_date', [$filters['from'], $filters['to']])
            ->when($filters['partner_id'], fn ($q, $v) => $q->where('delivery_partner_id', $v))
            ->when($filters['scope'] === 'approved', fn ($q) => $q->whereIn('status', ['approved', 'invoiced']))
            ->with(['partner', 'driver', 'allocations.allocatable'])
            ->get();

        $timesheets->each(fn ($t) => $t->allocations->each->setRelation('timesheet', $t));

        // Cost per run / per drop.
        $runs = $timesheets->flatMap->allocations
            ->filter(fn (DriverTimesheetAllocation $a) => $a->allocatable instanceof OptimalPath)
            ->groupBy('allocatable_id')
            ->map(function ($allocations) {
                $run = $allocations->first()->allocatable;
                $cost = (int) $allocations->sum('allocated_cost_ex_gst_cents');
                $stops = $run->stopCount();

                return [
                    'run_id' => $run->id,
                    'work_date' => $run->workDate(),
                    'driver' => $allocations->first()->timesheet?->driverDisplayName(),
                    'timesheets' => $allocations->pluck('driver_timesheet_id')->unique()->implode(', '),
                    'stops' => $stops,
                    'cost_ex_gst_cents' => $cost,
                    'cost_per_drop_cents' => $stops > 0 ? intdiv($cost + intdiv($stops, 2), $stops) : null,
                ];
            })
            ->sortBy([['work_date', 'asc'], ['run_id', 'asc']])
            ->values();

        // Weekly totals per partner (weeks start Monday).
        $weekly = $timesheets
            ->groupBy(fn ($t) => $t->delivery_partner_id.'|'.Carbon::parse($t->work_date)->startOfWeek(Carbon::MONDAY)->toDateString())
            ->map(fn ($group, $key) => [
                'partner' => $group->first()->partner?->name,
                'week_start' => explode('|', $key)[1],
                'timesheets' => $group->count(),
                'billable_minutes' => (int) $group->sum('total_billable_minutes'),
                'ex_gst_cents' => (int) $group->sum('cost_ex_gst_cents'),
                'gst_cents' => (int) $group->sum('gst_cents'),
                'inc_gst_cents' => (int) $group->sum('cost_inc_gst_cents'),
            ])
            ->sortBy([['week_start', 'asc'], ['partner', 'asc']])
            ->values();

        return view('timesheets.reports', [
            'filters' => $filters,
            'runs' => $runs,
            'weekly' => $weekly,
            'partners' => DeliveryPartner::orderBy('name')->get(),
        ]);
    }

    /** Standalone quoting calculator (no save); uses the preview endpoint. */
    public function calculator()
    {
        $cards = PartnerRateCard::with('partner')->orderBy('delivery_partner_id')->orderByDesc('effective_from')->get();
        $today = now(config('timesheets.timezone'))->toDateString();

        return view('timesheets.calculator', [
            'cards' => $cards,
            'defaultCardId' => $cards->first(fn ($c) => $c->effective_from <= $today && (! $c->effective_to || $c->effective_to >= $today))?->id
                ?? $cards->first()?->id,
        ]);
    }
}
