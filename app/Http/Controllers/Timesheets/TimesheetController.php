<?php

namespace App\Http\Controllers\Timesheets;

use App\Exceptions\NoActiveRateCardException;
use App\Exceptions\TimesheetLockedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DriverTimesheetRequest;
use App\Models\DeliveryPartner;
use App\Models\DriverTimesheet;
use App\Models\OptimalPath;
use App\Models\PartnerRateCard;
use App\Models\User;
use App\Services\Timesheets\ContractorCostCalculator;
use App\Services\Timesheets\OverlapDetector;
use App\Services\Timesheets\RunLookup;
use App\Services\Timesheets\ShiftTimes;
use App\Services\Timesheets\TimesheetAllocator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TimesheetController extends Controller
{
    /** Changing any of these on a driver_app timesheet is a correction. */
    private const CORRECTABLE = ['started_at', 'finished_at', 'break_minutes'];

    public function __construct(
        private ContractorCostCalculator $calculator,
        private TimesheetAllocator $allocator,
        private RunLookup $runs,
        private OverlapDetector $overlaps,
    ) {
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $query = $this->filteredQuery($filters);

        $totals = (clone $query)->toBase()->selectRaw(
            'COUNT(*) as count, COALESCE(SUM(total_billable_minutes),0) as minutes, COALESCE(SUM(cost_ex_gst_cents),0) as ex_gst, '
            .'COALESCE(SUM(gst_cents),0) as gst, COALESCE(SUM(cost_inc_gst_cents),0) as inc_gst'
        )->first();

        $timesheets = $query->with(['partner', 'driver'])
            ->withCount('allocations')
            ->orderByDesc('work_date')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        return view('timesheets.index', [
            'timesheets' => $timesheets,
            'totals' => $totals,
            'filters' => $filters,
            'staleCount' => DriverTimesheet::staleOpen()->count(),
            'staleHours' => (int) config('timesheets.stale_open_hours'),
            'partners' => DeliveryPartner::orderBy('name')->get(),
            'drivers' => User::whereIn('role', ['driver', 'employee'])->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Also the "Add another" target: partner/driver/date can be prefilled by query. */
    public function create(Request $request)
    {
        $this->authorize('create', DriverTimesheet::class);

        $timesheet = new DriverTimesheet([
            'work_date' => $request->query('work_date', now(config('timesheets.timezone'))->toDateString()),
            'delivery_partner_id' => $request->query('delivery_partner_id')
                ?? DeliveryPartner::where('is_active', true)->orderBy('name')->value('id'),
            'driver_id' => $request->query('driver_id'),
            'driver_name' => $request->query('driver_name'),
        ]);

        return $this->form($timesheet);
    }

    public function store(DriverTimesheetRequest $request): RedirectResponse
    {
        $this->authorize('create', DriverTimesheet::class);

        $timesheet = new DriverTimesheet(['source' => 'manual', 'status' => 'draft']);
        $this->persist($timesheet, $request);

        return $this->afterSave($request, $timesheet, 'Timesheet created.');
    }

    public function edit(DriverTimesheet $timesheet)
    {
        $this->authorize('view', $timesheet);

        return $this->form($timesheet->load('allocations.allocatable', 'rateCard', 'approver', 'editor'));
    }

    public function update(DriverTimesheetRequest $request, DriverTimesheet $timesheet): RedirectResponse
    {
        $this->authorize('update', $timesheet);

        $this->persist($timesheet, $request);

        return $this->afterSave($request, $timesheet, 'Timesheet saved.');
    }

    public function destroy(DriverTimesheet $timesheet): RedirectResponse
    {
        $this->authorize('delete', $timesheet);
        $timesheet->delete();

        return redirect()->route('timesheets.index')->with('success', 'Timesheet deleted.');
    }

    public function submit(DriverTimesheet $timesheet): RedirectResponse
    {
        $this->authorize('submit', $timesheet);
        $timesheet->update(['status' => 'submitted']);

        return back()->with('success', 'Timesheet submitted.');
    }

    public function approve(Request $request, DriverTimesheet $timesheet): RedirectResponse
    {
        $this->authorize('approve', $timesheet);

        $timesheet->forceFill([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ])->save();

        return back()->with('success', 'Timesheet approved and locked.');
    }

    public function markInvoiced(Request $request, DriverTimesheet $timesheet): RedirectResponse
    {
        $this->authorize('markInvoiced', $timesheet);

        $data = $request->validate(['partner_invoice_ref' => ['nullable', 'string', 'max:255']]);

        $timesheet->forceFill([
            'status' => 'invoiced',
            'partner_invoice_ref' => $data['partner_invoice_ref'] ?? $timesheet->partner_invoice_ref,
        ])->save();

        return back()->with('success', 'Timesheet marked as invoiced.');
    }

    public function revert(DriverTimesheet $timesheet): RedirectResponse
    {
        $this->authorize('revertToDraft', $timesheet);

        $timesheet->forceFill(['status' => 'draft', 'approved_by' => null, 'approved_at' => null])->save();

        return back()->with('success', 'Timesheet reverted to draft and unlocked.');
    }

    /**
     * Live cost preview: runs the same calculator (and the same shift-time
     * parsing) as the save path. Accepts partner_rate_card_id, or
     * delivery_partner_id + work_date (an optional timesheet_id keeps that
     * timesheet's snapshot card), plus worked_minutes or started_at /
     * finished_at / break_minutes. Also returns duplicate warnings.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'timesheet_id' => ['nullable', 'integer', Rule::exists('driver_timesheets', 'id')],
            'partner_rate_card_id' => ['nullable', 'integer', Rule::exists('partner_rate_cards', 'id')],
            'delivery_partner_id' => ['nullable', 'required_without:partner_rate_card_id', 'integer', Rule::exists('delivery_partners', 'id')],
            'work_date' => ['nullable', 'required_without:partner_rate_card_id', 'date_format:Y-m-d'],
            'driver_id' => ['nullable', 'integer'],
            'driver_name' => ['nullable', 'string', 'max:255'],
            'billing_basis' => ['nullable', Rule::in(['job', 'run', 'day'])],
            'worked_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'started_at' => ['nullable', 'string', 'regex:'.ShiftTimes::INPUT_PATTERN],
            'finished_at' => ['nullable', 'string', 'regex:'.ShiftTimes::INPUT_PATTERN],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'run_ids' => ['nullable', 'array'],
            'run_ids.*' => ['integer', Rule::exists('optimal_paths', 'id')],
            'run_minutes' => ['nullable', 'array'],
            'run_minutes.*' => ['nullable', 'integer', 'min:0'],
        ]);

        $card = $this->previewCard($data);
        if (! $card) {
            return response()->json([
                'message' => NoActiveRateCardException::describe((int) $data['delivery_partner_id'], $data['work_date']).' — edit rate cards',
                'rate_cards_url' => NoActiveRateCardException::rateCardsUrl((int) $data['delivery_partner_id']),
            ], 422);
        }

        $shift = null;
        $quote = array_key_exists('worked_minutes', $data) && $data['worked_minutes'] !== null;

        if ($quote) {
            $raw = (int) $data['worked_minutes'];
        } else {
            $shift = ShiftTimes::resolve($data['work_date'] ?? '', $data['started_at'] ?? null, $data['finished_at'] ?? null);
            if ($problem = $shift->problem()) {
                return response()->json(['message' => $problem, 'times' => $shift->toArray()], 422);
            }
            $raw = ContractorCostCalculator::workedMinutesBetween($shift->start, $shift->finish, (int) ($data['break_minutes'] ?? 0));
        }

        $breakdown = $this->calculator->calculate($card, $raw);

        $allocations = [];
        $allocationMethod = null;
        if (! empty($data['run_ids'])) {
            $runs = OptimalPath::whereIn('id', $data['run_ids'])->get()->keyBy('id');
            $rows = [];
            foreach ($data['run_ids'] as $id) {
                $minutes = $data['run_minutes'][$id] ?? null;
                $rows[$id] = ['minutes' => $minutes === null ? null : (int) $minutes, 'stops' => $runs[$id]->stopCount()];
            }
            $split = $this->allocator->split($breakdown->exGstCents, $rows);
            foreach ($split['amounts'] as $id => $cents) {
                $stops = $rows[$id]['stops'];
                $allocations[] = [
                    'run_id' => $id,
                    'stops' => $stops,
                    'cost_ex_gst_cents' => $cents,
                    'cost_per_drop_cents' => $stops > 0 ? intdiv($cents + intdiv($stops, 2), $stops) : null,
                ];
            }
            $allocationMethod = $split['method'];
        }

        $warnings = [];
        if (! $quote && ! empty($data['work_date'])) {
            $warnings = OverlapDetector::messages($this->overlaps->find(
                isset($data['driver_id']) ? (int) $data['driver_id'] : null,
                $data['driver_name'] ?? null,
                $data['work_date'],
                $shift?->start,
                $shift?->finish,
                isset($data['timesheet_id']) ? (int) $data['timesheet_id'] : null,
            ));
        }

        if ($warning = self::multiRunWarning(($data['billing_basis'] ?? null) ?: $card->billing_basis, count($data['run_ids'] ?? []))) {
            $warnings[] = $warning;
        }

        return response()->json([
            'rate_card' => [
                'id' => $card->id,
                'label' => $card->label(),
                'effective_from' => $card->effective_from,
                'hourly_rate_cents' => $card->hourly_rate_cents,
                'rounding' => $card->rounding_increment_minutes.' min '.$card->rounding_mode,
            ],
            'breakdown' => $breakdown->toArray(),
            // No finish yet: the figure is the minimum so far, not a final cost.
            'in_progress' => $shift !== null && $shift->start !== null && $shift->finish === null,
            'times' => $shift?->toArray(),
            'warnings' => $warnings,
            'allocation_method' => $allocationMethod,
            'allocations' => $allocations,
        ]);
    }

    /** Runs a timesheet may cover: driver's runs for work_date and the day before. */
    public function runs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver_id' => ['nullable', 'integer'],
            'work_date' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json(['runs' => $this->runs->candidates($data['driver_id'] ?? null, $data['work_date'])->values()]);
    }

    /** CSV of approved timesheets (default status: approved) for invoice reconciliation. */
    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $filters['status'] = $filters['status'] ?: 'approved';
        $tz = config('timesheets.timezone');

        $timesheets = $this->filteredQuery($filters)
            ->with(['partner', 'driver', 'rateCard', 'approver', 'allocations'])
            ->orderBy('work_date')->orderBy('id')
            ->get();

        $filename = sprintf('timesheets-%s-%s.csv', $filters['status'], now($tz)->format('Ymd-His'));

        return response()->streamDownload(function () use ($timesheets, $tz) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'timesheet_id', 'partner', 'work_date', 'driver', 'billing_basis', 'started_at', 'finished_at',
                'break_minutes', 'worked_minutes', 'billable_work_minutes', 'travel_minutes', 'total_billable_minutes',
                'total_billable_hours', 'hourly_rate', 'cost_ex_gst', 'gst', 'cost_inc_gst', 'run_ids',
                'status', 'partner_invoice_ref', 'approved_by', 'approved_at',
            ]);
            foreach ($timesheets as $t) {
                fputcsv($out, [
                    $t->id,
                    $t->partner?->name,
                    $t->work_date,
                    $t->driverDisplayName(),
                    $t->billing_basis,
                    $t->started_at?->setTimezone($tz)->format('Y-m-d H:i'),
                    $t->finished_at?->setTimezone($tz)->format('Y-m-d H:i'),
                    $t->break_minutes,
                    $t->worked_minutes,
                    $t->billable_work_minutes,
                    $t->travel_minutes,
                    $t->total_billable_minutes,
                    number_format($t->total_billable_minutes / 60, 2, '.', ''),
                    self::money($t->rateCard?->hourly_rate_cents ?? 0),
                    self::money($t->cost_ex_gst_cents),
                    self::money($t->gst_cents),
                    self::money($t->cost_inc_gst_cents),
                    $t->allocations->pluck('allocatable_id')->implode(' '),
                    $t->status,
                    $t->partner_invoice_ref,
                    $t->approver?->name,
                    $t->approved_at?->setTimezone($tz)->format('Y-m-d H:i'),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function persist(DriverTimesheet $timesheet, DriverTimesheetRequest $request): void
    {
        try {
            DB::transaction(function () use ($timesheet, $request) {
                $timesheet->fill($request->timesheetAttributes());
                $this->recordCorrection($timesheet, $request);
                $timesheet->save();
                $this->syncRuns($timesheet, $request->runs());
            });
        } catch (NoActiveRateCardException $e) {
            // Shown with a link to the partner's rate cards (see partials/flash).
            $message = NoActiveRateCardException::describe($e->partnerId, $e->date).' — edit rate cards';
            session()->flash('missing_rate_card', ['message' => $message, 'url' => NoActiveRateCardException::rateCardsUrl($e->partnerId)]);

            throw ValidationException::withMessages(['work_date' => $message]);
        } catch (TimesheetLockedException $e) {
            abort(409, $e->getMessage());
        }
    }

    /**
     * Admin change to a driver_app timesheet's times/break: a reason is
     * required, and the driver's originals are kept (set once, first edit).
     */
    private function recordCorrection(DriverTimesheet $timesheet, DriverTimesheetRequest $request): void
    {
        if (! $timesheet->exists || $timesheet->source !== 'driver_app' || ! $timesheet->isDirty(self::CORRECTABLE)) {
            return;
        }

        $reason = trim((string) $request->input('edit_reason'));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'edit_reason' => 'Give a reason when changing the times on a timesheet recorded by the driver app.',
            ]);
        }

        if ($timesheet->edited_at === null) {
            $timesheet->forceFill([
                'original_started_at' => $timesheet->getOriginal('started_at'),
                'original_finished_at' => $timesheet->getOriginal('finished_at'),
                'original_break_minutes' => $timesheet->getOriginal('break_minutes'),
            ]);
        }

        $timesheet->forceFill([
            'edited_by' => $request->user()->id,
            'edited_at' => now(),
            'edit_reason' => $reason,
        ]);
    }

    private function afterSave(DriverTimesheetRequest $request, DriverTimesheet $timesheet, string $message): RedirectResponse
    {
        $warnings = OverlapDetector::messages($this->overlaps->find(
            $timesheet->driver_id,
            $timesheet->driver_name,
            (string) $timesheet->work_date,
            $timesheet->started_at,
            $timesheet->finished_at,
            $timesheet->id,
        ));

        if ($warning = self::multiRunWarning($timesheet->billing_basis, $timesheet->allocations()->count())) {
            $warnings[] = $warning;
        }

        // Bulk catch-up: "Save & add another" keeps the date, "Save & next day" moves it on.
        $nextDay = $request->boolean('next_day');
        $redirect = $request->boolean('add_another') || $nextDay
            ? redirect()->route('timesheets.create', array_filter([
                'delivery_partner_id' => $timesheet->delivery_partner_id,
                'driver_id' => $timesheet->driver_id,
                'driver_name' => $timesheet->driver_name,
                'work_date' => $nextDay
                    ? Carbon::parse($timesheet->work_date)->addDay()->toDateString()
                    : $timesheet->work_date,
            ]))->with('success', $message.($nextDay ? ' Now the next day.' : ' Add the next one.'))
            : redirect()->route('timesheets.edit', $timesheet)->with('success', $message);

        return $warnings ? $redirect->with('warnings', $warnings) : $redirect;
    }

    /** Non-blocking: run/job billing normally books one run per timesheet. */
    private static function multiRunWarning(?string $basis, int $runCount): ?string
    {
        return in_array($basis, ['run', 'job'], true) && $runCount > 1
            ? ucfirst($basis).' billing: each run is normally its own booking with its own minimum.'
            : null;
    }

    /** @param array<int, ?int> $runs run id => allocated minutes */
    private function syncRuns(DriverTimesheet $timesheet, array $runs): void
    {
        $type = (new OptimalPath())->getMorphClass();

        $timesheet->allocations()
            ->where(fn ($q) => $q->where('allocatable_type', '!=', $type)->orWhereNotIn('allocatable_id', array_keys($runs)))
            ->delete();

        foreach ($runs as $runId => $minutes) {
            $timesheet->allocations()->updateOrCreate(
                ['allocatable_type' => $type, 'allocatable_id' => $runId],
                ['allocated_minutes' => $minutes],
            );
        }

        $this->allocator->apply($timesheet);
    }

    private function form(DriverTimesheet $timesheet)
    {
        $tz = config('timesheets.timezone');
        $selected = $timesheet->exists
            ? $timesheet->allocations->filter(fn ($a) => $a->allocatable instanceof OptimalPath)
                ->mapWithKeys(fn ($a) => [$a->allocatable_id => $a->allocated_minutes])->all()
            : [];

        $workDate = (string) old('work_date', $timesheet->work_date);
        $initialRuns = $this->runs->candidates($timesheet->driver_id, $workDate)->keyBy('id');
        // Keep already-linked runs visible even if they fall outside the window.
        foreach ($timesheet->exists ? $timesheet->allocations : [] as $allocation) {
            if ($allocation->allocatable instanceof OptimalPath && ! $initialRuns->has($allocation->allocatable_id)) {
                $initialRuns->put($allocation->allocatable_id, RunLookup::describe($allocation->allocatable));
            }
        }

        // Contractor drivers (users with a delivery partner), plus the current driver.
        $drivers = User::whereNotNull('delivery_partner_id')
            ->when($timesheet->driver_id, fn ($q, $id) => $q->orWhere('id', $id))
            ->orderBy('name')->get(['id', 'name', 'delivery_partner_id']);

        return view('timesheets.form', [
            'timesheet' => $timesheet,
            'partners' => DeliveryPartner::orderBy('name')->get(),
            'drivers' => $drivers,
            'today' => now($tz)->toDateString(),
            // Alpine compares <option> values as strings; old() restores input after a validation error.
            'initial' => [
                'timesheet_id' => $timesheet->id,
                'source' => $timesheet->source ?? 'manual',
                'delivery_partner_id' => (string) old('delivery_partner_id', $timesheet->delivery_partner_id ?? ''),
                'driver_id' => (string) old('driver_id', $timesheet->driver_id ?? ''),
                'driver_name' => old('driver_name', $timesheet->driver_name),
                'work_date' => $workDate,
                'billing_basis' => (string) old('billing_basis', $timesheet->billing_basis ?? ''),
                'started_at' => old('started_at', $timesheet->started_at?->copy()->setTimezone($tz)->format('H:i')),
                'finished_at' => old('finished_at', $timesheet->finished_at?->copy()->setTimezone($tz)->format('H:i')),
                'original_times' => [
                    'started_at' => $timesheet->started_at?->copy()->setTimezone($tz)->format('H:i'),
                    'finished_at' => $timesheet->finished_at?->copy()->setTimezone($tz)->format('H:i'),
                    'break_minutes' => (string) ($timesheet->break_minutes ?? 0),
                ],
                'break_minutes' => (string) old('break_minutes', $timesheet->break_minutes ?? 0),
                'edit_reason' => old('edit_reason', ''),
                'run_ids' => array_map('strval', old('run_ids', array_keys($selected))),
                'run_minutes' => (object) old('run_minutes', $selected),
                'runs' => $initialRuns->values(),
            ],
            'readOnly' => $timesheet->exists && ! auth()->user()->can('update', $timesheet),
        ]);
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'partner_id' => ['nullable', 'integer'],
            'driver_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(DriverTimesheet::STATUSES)],
            'open' => ['nullable', Rule::in(['stale'])],
        ]);

        return array_merge(['partner_id' => null, 'driver_id' => null, 'from' => null, 'to' => null, 'status' => null, 'open' => null], $data);
    }

    private function filteredQuery(array $f): Builder
    {
        return DriverTimesheet::query()
            ->when($f['partner_id'], fn ($q, $v) => $q->where('delivery_partner_id', $v))
            ->when($f['driver_id'], fn ($q, $v) => $q->where('driver_id', $v))
            ->when($f['from'], fn ($q, $v) => $q->where('work_date', '>=', $v))
            ->when($f['to'], fn ($q, $v) => $q->where('work_date', '<=', $v))
            ->when($f['status'], fn ($q, $v) => $q->where('status', $v))
            ->when(($f['open'] ?? null) === 'stale', fn ($q) => $q->staleOpen());
    }

    private function previewCard(array $data): ?PartnerRateCard
    {
        if (! empty($data['partner_rate_card_id'])) {
            return PartnerRateCard::find($data['partner_rate_card_id']);
        }

        if (! empty($data['timesheet_id'])) {
            $existing = DriverTimesheet::find($data['timesheet_id']);
            if ($existing
                && (int) $existing->delivery_partner_id === (int) $data['delivery_partner_id']
                && (string) $existing->work_date === $data['work_date']) {
                return $existing->rateCard;
            }
        }

        // Resolved by the work date, not today: backdated entries use the card in force then.
        return PartnerRateCard::activeFor((int) $data['delivery_partner_id'], $data['work_date']);
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
