<?php

namespace App\Services\Timesheets;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A timestamp sent by the driver app (possibly recorded offline), checked
 * against the time the server received the request.
 */
final class DeviceTime
{
    /** ISO 8601 with a UTC offset or Z, e.g. 2026-12-14T06:00:00+10:00 or 2026-12-13T20:00:00Z. */
    public const PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/';

    public const FORMAT_MESSAGE = 'The :attribute must be an ISO 8601 time with a UTC offset, e.g. 2026-12-14T06:00:00+10:00.';

    /**
     * The device time in app time (UTC), or $received when none was sent.
     *
     * @throws ValidationException when too far in the future or too old
     */
    public static function resolve(?string $input, Carbon $received, string $field): Carbon
    {
        if ($input === null || $input === '') {
            return $received->copy();
        }

        $time = Carbon::parse($input)->setTimezone(config('app.timezone'));
        $ahead = (int) config('timesheets.max_device_clock_ahead_minutes');
        $maxAge = (int) config('timesheets.max_device_time_age_hours');

        if ($time->gt($received->copy()->addMinutes($ahead))) {
            throw ValidationException::withMessages([
                $field => 'The '.self::label($field)." is more than {$ahead} minutes in the future. Check the phone's clock.",
            ]);
        }

        if ($time->lt($received->copy()->subHours($maxAge))) {
            throw ValidationException::withMessages([
                $field => 'The '.self::label($field)." is more than {$maxAge} hours old, so it can't be synced. Ask the office to enter this timesheet.",
            ]);
        }

        return $time;
    }

    /** Whole minutes the device time lags the received time (0 if ahead). */
    public static function lagMinutes(Carbon $device, Carbon $received): int
    {
        return max(0, intdiv($received->getTimestamp() - $device->getTimestamp(), 60));
    }

    private static function label(string $field): string
    {
        return $field === 'started_at' ? 'clock-on time' : 'clock-off time';
    }
}
