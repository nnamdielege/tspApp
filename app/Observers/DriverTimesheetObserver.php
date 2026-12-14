<?php

namespace App\Observers;

use App\Exceptions\NoActiveRateCardException;
use App\Exceptions\TimesheetLockedException;
use App\Models\DriverTimesheet;
use App\Models\PartnerRateCard;
use App\Services\Timesheets\ContractorCostCalculator;
use App\Services\Timesheets\TimesheetAllocator;

class DriverTimesheetObserver
{
    /** Columns that may still change on an approved/invoiced timesheet. */
    private const LOCKED_WRITABLE = ['status', 'partner_invoice_ref', 'approved_by', 'approved_at', 'updated_at'];

    public function __construct(
        private ContractorCostCalculator $calculator,
        private TimesheetAllocator $allocator,
    ) {
    }

    public function saving(DriverTimesheet $timesheet): void
    {
        if ($timesheet->exists && in_array($timesheet->getOriginal('status'), DriverTimesheet::LOCKED_STATUSES, true)) {
            // Locked: only status transitions / invoice ref; the figures stay as approved.
            $blocked = array_diff(array_keys($timesheet->getDirty()), self::LOCKED_WRITABLE);
            if ($blocked !== []) {
                throw new TimesheetLockedException();
            }

            return;
        }

        $this->resolveRateCard($timesheet);

        $card = $timesheet->rateCard;
        $timesheet->billing_basis ??= $card->billing_basis;

        $raw = ContractorCostCalculator::workedMinutesBetween(
            $timesheet->started_at,
            $timesheet->finished_at,
            (int) $timesheet->break_minutes,
        );

        $timesheet->forceFill($this->calculator->calculate($card, $raw)->timesheetAttributes());
    }

    public function saved(DriverTimesheet $timesheet): void
    {
        if (! $timesheet->isLocked()) {
            $this->allocator->apply($timesheet);
        }
    }

    private function resolveRateCard(DriverTimesheet $timesheet): void
    {
        $needsCard = ! $timesheet->partner_rate_card_id
            || (($timesheet->isDirty('delivery_partner_id') || $timesheet->isDirty('work_date'))
                && ! $timesheet->isDirty('partner_rate_card_id'));

        if ($needsCard) {
            $card = PartnerRateCard::activeFor((int) $timesheet->delivery_partner_id, (string) $timesheet->work_date);

            if (! $card) {
                throw NoActiveRateCardException::for((int) $timesheet->delivery_partner_id, (string) $timesheet->work_date);
            }

            $timesheet->partner_rate_card_id = $card->id;
            $timesheet->setRelation('rateCard', $card);

            return;
        }

        if (! $timesheet->relationLoaded('rateCard') || $timesheet->rateCard?->id !== (int) $timesheet->partner_rate_card_id) {
            $timesheet->load('rateCard');
        }
    }
}
