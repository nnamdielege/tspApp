<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One booking of a contractor driver: the unit the partner's minimum applies to.
 * Calculated fields are filled by DriverTimesheetObserver; work_date is a plain
 * Y-m-d string in the timesheets timezone.
 */
class DriverTimesheet extends Model
{
    use SoftDeletes;

    public const STATUSES = ['draft', 'submitted', 'approved', 'invoiced'];

    public const LOCKED_STATUSES = ['approved', 'invoiced'];

    /** Calculated by the server on save; never mass-assigned from input. */
    public const CALCULATED = [
        'worked_minutes', 'billable_work_minutes', 'travel_minutes', 'total_billable_minutes',
        'cost_ex_gst_cents', 'gst_cents', 'cost_inc_gst_cents',
    ];

    protected $fillable = [
        'delivery_partner_id',
        'partner_rate_card_id',
        'driver_id',
        'driver_name',
        'work_date',
        'billing_basis',
        'started_at',
        'finished_at',
        'break_minutes',
        'source',
        'status',
        'partner_invoice_ref',
        'notes',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'approved_at' => 'datetime',
        'original_started_at' => 'datetime',
        'original_finished_at' => 'datetime',
        'original_break_minutes' => 'integer',
        'edited_at' => 'datetime',
        'received_started_at' => 'datetime',
        'received_finished_at' => 'datetime',
        'synced_late' => 'boolean',
        'synced_late_minutes' => 'integer',
        'break_minutes' => 'integer',
        'worked_minutes' => 'integer',
        'billable_work_minutes' => 'integer',
        'travel_minutes' => 'integer',
        'total_billable_minutes' => 'integer',
        'cost_ex_gst_cents' => 'integer',
        'gst_cents' => 'integer',
        'cost_inc_gst_cents' => 'integer',
    ];

    protected $attributes = [
        'break_minutes' => 0,
        'source' => 'manual',
        'status' => 'draft',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(DeliveryPartner::class, 'delivery_partner_id');
    }

    public function rateCard(): BelongsTo
    {
        return $this->belongsTo(PartnerRateCard::class, 'partner_rate_card_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(DriverTimesheetAllocation::class);
    }

    public function isLocked(): bool
    {
        return in_array($this->status, self::LOCKED_STATUSES, true);
    }

    /** Clocked on from the driver app (or started) and not yet clocked off. */
    public function isOpen(): bool
    {
        return $this->status === 'draft' && $this->started_at !== null && $this->finished_at === null;
    }

    /** Started but no finish yet: the stored cost is only the minimum so far. */
    public function isInProgress(): bool
    {
        return $this->started_at !== null && $this->finished_at === null;
    }

    /** In progress for longer than timesheets.stale_open_hours. */
    public function isStaleOpen(): bool
    {
        return $this->isInProgress()
            && $this->started_at->lt(now()->subHours((int) config('timesheets.stale_open_hours')));
    }

    /** True once an admin has adjusted a driver-app timesheet's times. */
    public function wasAdjusted(): bool
    {
        return $this->edited_at !== null;
    }

    /**
     * "Driver: 6:02am–1:15pm → Adjusted: 6:00am–1:30pm (reason)", or null if
     * an admin never adjusted this timesheet. Break shown only if it changed.
     */
    public function adjustmentSummary(): ?string
    {
        if (! $this->wasAdjusted()) {
            return null;
        }

        $tz = config('timesheets.timezone');
        $time = fn ($at) => $at ? $at->copy()->setTimezone($tz)->format('g:ia') : 'open';
        $breakChanged = (int) $this->original_break_minutes !== (int) $this->break_minutes;
        $break = fn ($minutes) => $breakChanged ? ', '.(int) $minutes.' min break' : '';

        return sprintf('Driver: %s–%s%s → Adjusted: %s–%s%s (%s)',
            $time($this->original_started_at), $time($this->original_finished_at), $break($this->original_break_minutes),
            $time($this->started_at), $time($this->finished_at), $break($this->break_minutes),
            $this->edit_reason,
        );
    }

    /**
     * Record when the server received a clock-on/off whose time came from the
     * device, and flag it if it arrived more than timesheets.synced_late_minutes
     * after it happened (offline entry).
     */
    public function recordDeviceSync(): void
    {
        $lags = [];
        foreach (['started_at' => 'received_started_at', 'finished_at' => 'received_finished_at'] as $device => $received) {
            if ($this->{$device} && $this->{$received}) {
                $lags[] = \App\Services\Timesheets\DeviceTime::lagMinutes($this->{$device}, $this->{$received});
            }
        }

        $lag = $lags === [] ? 0 : max($lags);
        $late = $lag > (int) config('timesheets.synced_late_minutes');

        $this->forceFill([
            'synced_late' => $late || (bool) $this->synced_late,
            'synced_late_minutes' => $late ? max($lag, (int) $this->synced_late_minutes) : $this->synced_late_minutes,
        ]);
    }

    /** "Synced late (+2h 30m)", or null. */
    public function syncedLateLabel(): ?string
    {
        if (! $this->synced_late) {
            return null;
        }

        $m = (int) $this->synced_late_minutes;

        return sprintf('Synced late (+%dh %dm)', intdiv($m, 60), $m % 60);
    }

    public function driverDisplayName(): string
    {
        return $this->driver?->name ?? $this->driver_name ?? '—';
    }

    public function scopeOpenFor(Builder $query, int $driverId): Builder
    {
        return $query->where('driver_id', $driverId)
            ->where('status', 'draft')
            ->whereNotNull('started_at')
            ->whereNull('finished_at');
    }

    /** Started, not finished, and started more than stale_open_hours ago. */
    public function scopeStaleOpen(Builder $query): Builder
    {
        return $query->whereNotNull('started_at')
            ->whereNull('finished_at')
            ->where('started_at', '<', now()->subHours((int) config('timesheets.stale_open_hours')));
    }

    public function attachRun(OptimalPath $run, ?int $minutes = null): DriverTimesheetAllocation
    {
        return $this->allocations()->firstOrCreate(
            ['allocatable_type' => $run->getMorphClass(), 'allocatable_id' => $run->getKey()],
            ['allocated_minutes' => $minutes, 'allocated_cost_ex_gst_cents' => 0],
        );
    }
}
