<?php

namespace App\Services\Timesheets;

use Illuminate\Support\Carbon;

/**
 * Turns admin-entered shift times into stored (app timezone / UTC) datetimes.
 *
 * Each of start/finish may be a time of day ("06:00") or a full local
 * datetime ("2026-12-14T06:00"), always in the timesheets timezone. A time of
 * day is placed on work_date; a finish time earlier than the start time means
 * the next day (overnight shift). Used by both the save path and the preview
 * so they always agree.
 */
final class ShiftTimes
{
    public const INPUT_PATTERN = '/^(\d{4}-\d{2}-\d{2}[T ])?\d{2}:\d{2}(:\d{2})?$/';

    private function __construct(
        public readonly ?Carbon $start,
        public readonly ?Carbon $finish,
        public readonly bool $overnight,
    ) {
    }

    public static function resolve(string $workDate, ?string $startInput, ?string $finishInput): self
    {
        $tz = config('timesheets.timezone');
        $start = self::parse($workDate, $startInput, $tz);
        $finish = self::parse($workDate, $finishInput, $tz);
        $overnight = false;

        if ($start && $finish && self::isTimeOnly($finishInput) && $finish->lt($start)) {
            $finish = $finish->addDay();
            $overnight = true;
        }

        return new self(
            $start?->setTimezone(config('app.timezone')),
            $finish?->setTimezone(config('app.timezone')),
            $overnight || ($start && $finish && ! $start->isSameDay($finish)),
        );
    }

    /** Elapsed minutes from start to finish, or null if either is missing. */
    public function spanMinutes(): ?int
    {
        return $this->start && $this->finish
            ? intdiv($this->finish->getTimestamp() - $this->start->getTimestamp(), 60)
            : null;
    }

    /** Validation message, or null when the times are acceptable. */
    public function problem(): ?string
    {
        $span = $this->spanMinutes();

        if ($span === null) {
            return null;
        }
        if ($span < 0) {
            return 'The finish must be after the start.';
        }
        if ($span > (int) config('timesheets.max_shift_minutes')) {
            return 'A shift cannot span more than '.intdiv((int) config('timesheets.max_shift_minutes'), 60).' hours.';
        }

        return null;
    }

    /** Local (timesheets timezone) description for the preview. */
    public function toArray(): array
    {
        $tz = config('timesheets.timezone');

        return [
            'start_local' => $this->start?->copy()->setTimezone($tz)->format('D j M, g:ia'),
            'finish_local' => $this->finish?->copy()->setTimezone($tz)->format('D j M, g:ia'),
            'overnight' => $this->overnight,
            'span_minutes' => $this->spanMinutes(),
        ];
    }

    private static function parse(string $workDate, ?string $input, string $tz): ?Carbon
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        return self::isTimeOnly($input)
            ? Carbon::parse($workDate.' '.$input, $tz)
            : Carbon::parse($input, $tz);
    }

    private static function isTimeOnly(?string $input): bool
    {
        return $input !== null && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', trim($input)) === 1;
    }
}
