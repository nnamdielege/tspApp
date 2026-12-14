<?php

namespace App\Services\Timesheets;

use App\Models\DeliveryPartner;
use App\Models\DriverTimesheet;
use App\Models\PartnerRateCard;
use App\Models\RateCardChange;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * All rate card changes go through here, so the rules and the audit trail
 * are in one place:
 *  - dates: effective_to >= effective_from; no two cards of a partner overlap
 *    (null effective_to = open-ended); a used card must still cover the
 *    work dates of every timesheet using it;
 *  - rates: free on an unused card; on a used card only when every timesheet
 *    using it is draft/submitted and recalculation is requested;
 *  - every changed field is logged to rate_card_changes.
 */
final class RateCardEditor
{
    public const DATE_FIELDS = ['effective_from', 'effective_to'];

    public const RATE_FIELDS = [
        'hourly_rate_cents', 'min_billable_minutes', 'travel_start_minutes', 'travel_end_minutes',
        'travel_counts_toward_minimum', 'rounding_increment_minutes', 'rounding_mode', 'gst_rate', 'billing_basis',
    ];

    /** Statuses whose stored costs may be recalculated. */
    public const RECALCULABLE = ['draft', 'submitted'];

    /**
     * Update dates and (optionally) rates of an existing card.
     *
     * @param  array{effective_from: string, effective_to: ?string}  $dates
     * @param  array<string, mixed>|null  $rates  null = rates not submitted (unchanged)
     * @return array{changed: int, recalculated: int}
     */
    public function update(PartnerRateCard $card, array $dates, ?array $rates, bool $recalculate, ?User $by): array
    {
        $errors = $this->dateErrors($card->delivery_partner_id, $dates['effective_from'], $dates['effective_to'], $card);

        $rateChanges = $rates === null ? [] : $this->diff($card, $rates, self::RATE_FIELDS);
        if ($rateChanges !== []) {
            $usage = $this->usage($card);
            if ($usage['total'] > 0 && $usage['locked'] > 0) {
                $errors['rates'] = sprintf(
                    'Used by %d %s — create a new version to change rates. (%d %s approved or invoiced.)',
                    $usage['total'], $usage['total'] === 1 ? 'timesheet' : 'timesheets',
                    $usage['locked'], $usage['locked'] === 1 ? 'is' : 'are',
                );
            } elseif ($usage['total'] > 0 && ! $recalculate) {
                $errors['recalculate'] = sprintf(
                    'Tick "Recalculate %d draft/submitted %s" to change the rates on a card in use.',
                    $usage['total'], $usage['total'] === 1 ? 'timesheet' : 'timesheets',
                );
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($card, $dates, $rates, $by) {
            $changes = $this->diff($card, $dates, self::DATE_FIELDS)
                + ($rates === null ? [] : $this->diff($card, $rates, self::RATE_FIELDS));

            if ($changes === []) {
                return ['changed' => 0, 'recalculated' => 0];
            }

            $card->forceFill(array_map(fn ($c) => $c['new'], $changes))->save();
            $this->log($card, $changes, $by);

            $ratesChanged = array_intersect(array_keys($changes), self::RATE_FIELDS) !== [];

            return [
                'changed' => count($changes),
                'recalculated' => $ratesChanged ? $this->recalculate($card) : 0,
            ];
        });
    }

    /** A card for a past period (closed range) before or between existing cards. */
    public function createHistorical(DeliveryPartner $partner, array $attributes, ?User $by): PartnerRateCard
    {
        if (empty($attributes['effective_to'])) {
            throw ValidationException::withMessages(['effective_to' => 'A historical card needs an end date.']);
        }

        $errors = $this->dateErrors($partner->id, $attributes['effective_from'], $attributes['effective_to']);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(fn () => $this->create($partner, $attributes, $by));
    }

    /**
     * A new open-ended version from $attributes['effective_from']; the current
     * open-ended card is closed the day before.
     */
    public function createVersion(DeliveryPartner $partner, array $attributes, ?User $by): PartnerRateCard
    {
        $from = $attributes['effective_from'];
        $current = $partner->rateCards()->whereNull('effective_to')->first();

        if ($current) {
            if ($current->effective_from >= $from) {
                throw ValidationException::withMessages([
                    'effective_from' => "The new version must start after the current card ({$current->effective_from}).",
                ]);
            }
            $closeOn = Carbon::parse($from)->subDay()->toDateString();
            $errors = $this->dateErrors($partner->id, $current->effective_from, $closeOn, $current);
            if ($errors !== []) {
                throw ValidationException::withMessages(['effective_from' => implode(' ', $errors)]);
            }
        }

        $errors = $this->dateErrors($partner->id, $from, null, $current);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($partner, $attributes, $current, $by, $from) {
            if ($current) {
                $closeOn = Carbon::parse($from)->subDay()->toDateString();
                $this->log($current, ['effective_to' => ['old' => null, 'new' => $closeOn]], $by);
                $current->forceFill(['effective_to' => $closeOn])->save();
            }

            return $this->create($partner, ['effective_to' => null] + $attributes, $by);
        });
    }

    /**
     * Re-run the calculator (observer) and allocator on draft/submitted
     * timesheets using the card. Approved/invoiced ones are never touched.
     */
    public function recalculate(PartnerRateCard $card): int
    {
        $timesheets = DriverTimesheet::query()
            ->where('partner_rate_card_id', $card->id)
            ->whereIn('status', self::RECALCULABLE)
            ->get();

        foreach ($timesheets as $timesheet) {
            $timesheet->setRelation('rateCard', $card->fresh());
            $timesheet->save(); // observer recalculates; saved() re-runs the allocator
        }

        return $timesheets->count();
    }

    /** @return array{total: int, locked: int, recalculable: int} live (non-deleted) timesheets using the card */
    public function usage(PartnerRateCard $card): array
    {
        $counts = DriverTimesheet::query()
            ->where('partner_rate_card_id', $card->id)
            ->selectRaw('status, COUNT(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n);

        $recalculable = (int) $counts->only(self::RECALCULABLE)->sum();

        return [
            'total' => (int) $counts->sum(),
            'locked' => (int) $counts->sum() - $recalculable,
            'recalculable' => $recalculable,
        ];
    }

    /** @return array<string, string> field => message */
    public function dateErrors(int $partnerId, string $from, ?string $to, ?PartnerRateCard $card = null): array
    {
        $errors = [];

        if ($to !== null && $to < $from) {
            $errors['effective_to'] = 'The end date must be on or after the start date.';

            return $errors;
        }

        $overlapping = PartnerRateCard::query()
            ->where('delivery_partner_id', $partnerId)
            ->when($card?->exists, fn ($q) => $q->whereKeyNot($card->id))
            ->when($to !== null, fn ($q) => $q->where('effective_from', '<=', $to))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->orderBy('effective_from')
            ->get();

        if ($overlapping->isNotEmpty()) {
            $errors['effective_from'] = 'These dates overlap '.$overlapping
                ->map(fn ($c) => sprintf('card #%d (%s to %s)', $c->id, self::date($c->effective_from), $c->effective_to ? self::date($c->effective_to) : 'open-ended'))
                ->implode(', ').'. Cards for the same partner cannot overlap.';
        }

        if ($card?->exists) {
            $range = DriverTimesheet::query()
                ->where('partner_rate_card_id', $card->id)
                ->selectRaw('MIN(work_date) as earliest, MAX(work_date) as latest')
                ->first();

            if ($range?->earliest && $from > (string) $range->earliest) {
                $errors['effective_from'] = trim(($errors['effective_from'] ?? '').' '.sprintf(
                    'The start date cannot be after %s: timesheets using this card start on that date.', self::date((string) $range->earliest)));
            }
            if ($range?->latest && $to !== null && $to < (string) $range->latest) {
                $errors['effective_to'] = sprintf(
                    'The end date cannot be before %s: timesheets using this card run until that date.', self::date((string) $range->latest));
            }
        }

        return $errors;
    }

    private function create(DeliveryPartner $partner, array $attributes, ?User $by): PartnerRateCard
    {
        $card = $partner->rateCards()->create($attributes);

        $changes = [];
        foreach ([...self::DATE_FIELDS, ...self::RATE_FIELDS] as $field) {
            $changes[$field] = ['old' => null, 'new' => $card->getAttribute($field)];
        }
        $this->log($card, $changes, $by);

        return $card;
    }

    /** @return array<string, array{old: mixed, new: mixed}> only the fields whose value changes */
    private function diff(PartnerRateCard $card, array $input, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $old = $card->getAttribute($field);
            $new = $input[$field];
            if (self::stringify($field, $old) !== self::stringify($field, $new)) {
                $changes[$field] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    private function log(PartnerRateCard $card, array $changes, ?User $by): void
    {
        foreach ($changes as $field => $change) {
            RateCardChange::create([
                'rate_card_id' => $card->id,
                'user_id' => $by?->id,
                'field' => $field,
                'old_value' => self::stringify($field, $change['old']),
                'new_value' => self::stringify($field, $change['new']),
            ]);
        }
    }

    private static function stringify(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'travel_counts_toward_minimum' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'yes' : 'no',
            'gst_rate' => number_format((float) $value, 4, '.', ''),
            'effective_from', 'effective_to' => substr((string) $value, 0, 10),
            default => (string) $value,
        };
    }

    private static function date(string $ymd): string
    {
        return Carbon::parse($ymd)->format('j M Y');
    }
}
