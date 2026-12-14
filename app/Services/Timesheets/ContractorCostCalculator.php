<?php

namespace App\Services\Timesheets;

use App\Models\PartnerRateCard;
use DateTimeInterface;

/**
 * Pure, stateless contractor cost calculation. The single source of truth for
 * timesheet costs: the observer, the preview endpoint and the standalone
 * calculator page all call this. All arithmetic is integer (minutes, cents);
 * halves round up.
 */
final class ContractorCostCalculator
{
    public function calculate(PartnerRateCard $card, int $rawWorkedMinutes): CostBreakdown
    {
        $raw = max(0, $rawWorkedMinutes);
        $worked = self::roundMinutes($raw, (int) $card->rounding_increment_minutes, (string) $card->rounding_mode);

        $minimum = (int) $card->min_billable_minutes;
        $travelStart = (int) $card->travel_start_minutes;
        $travelEnd = (int) $card->travel_end_minutes;
        $travel = $travelStart + $travelEnd;
        $towardMinimum = (bool) $card->travel_counts_toward_minimum;

        if ($towardMinimum) {
            $total = max($worked + $travel, $minimum);
            $minimumApplied = $worked + $travel < $minimum;
            // Whatever is not travel is billed as work.
            $billableWork = $total - $travel;
        } else {
            $billableWork = max($worked, $minimum);
            $minimumApplied = $worked < $minimum;
            $total = $billableWork + $travel;
        }

        $rate = (int) $card->hourly_rate_cents;
        $exGst = self::divRoundHalfUp($total * $rate, 60);

        $gstRate = number_format((float) $card->gst_rate, 4, '.', '');
        $gstBasisPoints = (int) round(((float) $gstRate) * 10000);
        $gst = self::divRoundHalfUp($exGst * $gstBasisPoints, 10000);

        return new CostBreakdown(
            rawWorkedMinutes: $raw,
            workedMinutes: $worked,
            minimumMinutes: $minimum,
            minimumApplied: $minimumApplied,
            travelCountsTowardMinimum: $towardMinimum,
            billableWorkMinutes: $billableWork,
            travelStartMinutes: $travelStart,
            travelEndMinutes: $travelEnd,
            travelMinutes: $travel,
            totalBillableMinutes: $total,
            hourlyRateCents: $rate,
            gstRate: $gstRate,
            exGstCents: $exGst,
            gstCents: $gst,
            incGstCents: $exGst + $gst,
        );
    }

    /** max(0, finish - start - break) in whole minutes; 0 if either time is missing. */
    public static function workedMinutesBetween(?DateTimeInterface $start, ?DateTimeInterface $finish, int $breakMinutes = 0): int
    {
        if ($start === null || $finish === null) {
            return 0;
        }

        $elapsed = intdiv($finish->getTimestamp() - $start->getTimestamp(), 60);

        return max(0, $elapsed - max(0, $breakMinutes));
    }

    public static function roundMinutes(int $minutes, int $increment, string $mode): int
    {
        if ($increment <= 1 || $minutes <= 0) {
            return max(0, $minutes);
        }

        return match ($mode) {
            'nearest' => intdiv(2 * $minutes + $increment, 2 * $increment) * $increment,
            default => intdiv($minutes + $increment - 1, $increment) * $increment,
        };
    }

    /** round($numerator / $denominator), halves up, for non-negative integers. */
    private static function divRoundHalfUp(int $numerator, int $denominator): int
    {
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }
}
