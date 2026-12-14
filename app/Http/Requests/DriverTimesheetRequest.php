<?php

namespace App\Http\Requests;

use App\Models\DriverTimesheet;
use App\Models\User;
use App\Services\Timesheets\ShiftTimes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Admin create/edit of a timesheet, including hindsight entry for past dates.
 * Start/finish are times of day (or full local datetimes) in the timesheets
 * timezone; see ShiftTimes. Calculated fields are never accepted from input.
 */
class DriverTimesheetRequest extends FormRequest
{
    private ?ShiftTimes $shift = null;

    public function authorize(): bool
    {
        return true; // controller authorizes via DriverTimesheetPolicy
    }

    public function rules(): array
    {
        $today = now(config('timesheets.timezone'))->toDateString();

        return [
            'delivery_partner_id' => ['required', 'integer', Rule::exists('delivery_partners', 'id')],
            'driver_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'driver_name' => ['nullable', 'string', 'max:255', 'required_without:driver_id'],
            'work_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'billing_basis' => ['nullable', Rule::in(['job', 'run', 'day'])],
            'started_at' => ['nullable', 'string', 'regex:'.ShiftTimes::INPUT_PATTERN],
            'finished_at' => ['nullable', 'string', 'regex:'.ShiftTimes::INPUT_PATTERN],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'edit_reason' => ['nullable', 'string', 'max:500'],
            'partner_invoice_ref' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'run_ids' => ['nullable', 'array'],
            'run_ids.*' => ['integer', 'distinct', Rule::exists('optimal_paths', 'id')],
            'run_minutes' => ['nullable', 'array'],
            'run_minutes.*' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ];
    }

    public function messages(): array
    {
        return [
            'work_date.before_or_equal' => 'The work date cannot be in the future.',
            'started_at.regex' => 'Enter the start as a time (e.g. 06:00).',
            'finished_at.regex' => 'Enter the finish as a time (e.g. 13:30).',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->filled('finished_at') && ! $this->filled('started_at')) {
                $validator->errors()->add('started_at', 'Enter a start time when a finish time is given.');

                return;
            }

            if ($problem = $this->shift()->problem()) {
                $validator->errors()->add('finished_at', $problem);
            }

            $this->validateDriverBelongsToPartner($validator);
        }];
    }

    public function shift(): ShiftTimes
    {
        return $this->shift ??= ShiftTimes::resolve(
            (string) $this->input('work_date'),
            $this->input('started_at'),
            $this->input('finished_at'),
        );
    }

    /** Timesheet attributes, with local times converted to app (UTC) time. */
    public function timesheetAttributes(): array
    {
        $data = $this->validated();

        return [
            'delivery_partner_id' => (int) $data['delivery_partner_id'],
            'driver_id' => $data['driver_id'] ?? null,
            'driver_name' => empty($data['driver_id']) ? ($data['driver_name'] ?? null) : null,
            'work_date' => $data['work_date'],
            'billing_basis' => $data['billing_basis'] ?? null,
            'started_at' => $this->shift()->start,
            'finished_at' => $this->shift()->finish,
            'break_minutes' => (int) ($data['break_minutes'] ?? 0),
            'partner_invoice_ref' => $data['partner_invoice_ref'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /** @return array<int, ?int> run id => allocated minutes (null = unspecified) */
    public function runs(): array
    {
        $minutes = $this->validated('run_minutes') ?? [];
        $runs = [];

        foreach ($this->validated('run_ids') ?? [] as $id) {
            $value = $minutes[$id] ?? null;
            $runs[(int) $id] = ($value === null || $value === '') ? null : (int) $value;
        }

        return $runs;
    }

    /**
     * A linked driver must be a contractor of the chosen partner. An existing
     * timesheet may keep its current driver even if their partner changed.
     */
    private function validateDriverBelongsToPartner(Validator $validator): void
    {
        $driverId = $this->input('driver_id');
        if (! $driverId) {
            return;
        }

        $existing = $this->route('timesheet');
        if ($existing instanceof DriverTimesheet && (int) $existing->driver_id === (int) $driverId) {
            return;
        }

        $driver = User::find($driverId);
        if (! $driver || (int) $driver->delivery_partner_id !== (int) $this->input('delivery_partner_id')) {
            $validator->errors()->add('driver_id', 'This driver is not a contractor of the selected delivery partner. Use the agency driver name instead.');
        }
    }
}
