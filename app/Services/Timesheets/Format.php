<?php

namespace App\Services\Timesheets;

/** Display helpers for the timesheet views. */
final class Format
{
    public static function money(?int $cents): string
    {
        return '$'.number_format(($cents ?? 0) / 100, 2);
    }

    public static function duration(?int $minutes): string
    {
        $minutes = (int) $minutes;

        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }
}
