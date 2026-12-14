<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DriverTimesheetResource;
use App\Models\DriverTimesheet;
use App\Models\OptimalPath;
use App\Models\PartnerRateCard;
use App\Services\Timesheets\DeviceTime;
use App\Services\Timesheets\OverlapDetector;
use App\Services\Timesheets\TimesheetAllocator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Driver-app timesheet endpoints. A driver only ever sees and changes their
 * own timesheets; rate/cost fields are hidden (see DriverTimesheetResource).
 */
class DriverTimesheetController extends Controller
{
    public function __construct(private TimesheetAllocator $allocator)
    {
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $timesheets = DriverTimesheet::query()
            ->where('driver_id', $request->user()->id)
            ->when($data['from'] ?? null, fn ($q, $from) => $q->where('work_date', '>=', $from))
            ->when($data['to'] ?? null, fn ($q, $to) => $q->where('work_date', '<=', $to))
            ->with(['allocations.allocatable', 'rateCard'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        return DriverTimesheetResource::collection($timesheets);
    }

    /** The authenticated driver's profile for the app (no partner details). */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'is_contractor' => $user->isContractor(),
        ]);
    }

    public function clockOn(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->isContractor()) {
            return response()->json(['message' => 'Clock-on is for contractor drivers only'], 403);
        }

        $received = now();
        $data = $request->validate([
            'run_ids' => ['nullable', 'array'],
            'run_ids.*' => ['integer', 'distinct', Rule::exists('optimal_paths', 'id')->where('employee_id', $user->id)],
            'started_at' => ['nullable', 'string', 'regex:'.DeviceTime::PATTERN],
        ], ['started_at.regex' => DeviceTime::FORMAT_MESSAGE]);

        // The driver app relies on this 409 body to recover the open timesheet.
        $open = DriverTimesheet::openFor($user->id)->with(['allocations.allocatable', 'rateCard'])->first();
        if ($open) {
            return (new DriverTimesheetResource($open))
                ->additional(['message' => 'Already clocked on.'])
                ->response()
                ->setStatusCode(409);
        }

        // Device time (offline clock-on) or now; it drives work_date, the rate card and costs.
        $startedAt = DeviceTime::resolve($data['started_at'] ?? null, $received, 'started_at');
        $workDate = $startedAt->copy()->setTimezone(config('timesheets.timezone'))->toDateString();

        $overlaps = app(OverlapDetector::class)->find($user->id, null, $workDate, $startedAt, null);
        if ($overlaps->isNotEmpty()) {
            throw ValidationException::withMessages([
                'started_at' => 'This clock-on time overlaps a timesheet you already have: '
                    .implode(' ', OverlapDetector::messages($overlaps)),
            ]);
        }

        $card = PartnerRateCard::activeFor((int) $user->delivery_partner_id, $workDate);

        if (! $card) {
            return response()->json(['message' => 'Your delivery partner has no active rate card. Contact the office.'], 422);
        }

        $runIds = $data['run_ids'] ?? [];
        if ($card->billing_basis !== 'day' && count($runIds) > 1) {
            throw ValidationException::withMessages([
                'run_ids' => "Only one run can be booked per timesheet ({$card->billing_basis} billing).",
            ]);
        }

        $timesheet = DB::transaction(function () use ($user, $card, $workDate, $runIds, $startedAt, $received) {
            $timesheet = new DriverTimesheet([
                'delivery_partner_id' => $user->delivery_partner_id,
                'partner_rate_card_id' => $card->id,
                'driver_id' => $user->id,
                'work_date' => $workDate,
                'started_at' => $startedAt,
                'source' => 'driver_app',
                'status' => 'draft',
            ]);
            $timesheet->forceFill(['received_started_at' => $received])->recordDeviceSync();
            $timesheet->save();

            foreach (OptimalPath::whereIn('id', $runIds)->get() as $run) {
                $timesheet->attachRun($run);
            }
            $this->allocator->apply($timesheet);

            return $timesheet;
        });

        $timesheet->load(['allocations.allocatable', 'rateCard']);

        return (new DriverTimesheetResource($timesheet))
            ->additional(['message' => 'Clocked on.'])
            ->response()
            ->setStatusCode(201);
    }

    public function clockOff(Request $request, DriverTimesheet $timesheet): JsonResponse
    {
        $this->authorize('view', $timesheet);

        $received = now();
        $data = $request->validate([
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'finished_at' => ['nullable', 'string', 'regex:'.DeviceTime::PATTERN],
        ], ['finished_at.regex' => DeviceTime::FORMAT_MESSAGE]);

        if (! $timesheet->isOpen()) {
            return response()->json(['message' => 'This timesheet is not clocked on.'], 409);
        }
        $this->authorize('clockOff', $timesheet);

        $finishedAt = DeviceTime::resolve($data['finished_at'] ?? null, $received, 'finished_at');

        if ($finishedAt->lte($timesheet->started_at)) {
            throw ValidationException::withMessages(['finished_at' => 'The clock-off time must be after the clock-on time.']);
        }
        $maxSpan = (int) config('timesheets.max_shift_minutes');
        if ($timesheet->started_at->diffInMinutes($finishedAt) > $maxSpan) {
            throw ValidationException::withMessages([
                'finished_at' => 'A shift cannot span more than '.intdiv($maxSpan, 60).' hours. Ask the office to correct this timesheet.',
            ]);
        }

        $timesheet->finished_at = $finishedAt;
        $timesheet->forceFill(['received_finished_at' => $received])->recordDeviceSync();
        if (array_key_exists('break_minutes', $data) && $data['break_minutes'] !== null) {
            $timesheet->break_minutes = $data['break_minutes'];
        }
        $timesheet->save();

        $timesheet->load(['allocations.allocatable', 'rateCard']);

        return (new DriverTimesheetResource($timesheet))
            ->additional(['message' => 'Clocked off.'])
            ->response();
    }

    public function submit(Request $request, DriverTimesheet $timesheet): JsonResponse
    {
        $this->authorize('view', $timesheet);

        if ($request->user()->cannot('submit', $timesheet)) {
            return response()->json(['message' => 'Only a clocked-off draft timesheet can be submitted.'], 409);
        }

        $timesheet->update(['status' => 'submitted']);
        $timesheet->load(['allocations.allocatable', 'rateCard']);

        return (new DriverTimesheetResource($timesheet))
            ->additional(['message' => 'Submitted.'])
            ->response();
    }
}
