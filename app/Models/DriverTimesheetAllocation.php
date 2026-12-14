<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class DriverTimesheetAllocation extends Model
{
    protected $fillable = [
        'driver_timesheet_id',
        'allocatable_type',
        'allocatable_id',
        'allocated_minutes',
        'allocated_cost_ex_gst_cents',
    ];

    protected $casts = [
        'allocated_minutes' => 'integer',
        'allocated_cost_ex_gst_cents' => 'integer',
    ];

    public function timesheet(): BelongsTo
    {
        return $this->belongsTo(DriverTimesheet::class, 'driver_timesheet_id');
    }

    public function allocatable(): MorphTo
    {
        return $this->morphTo();
    }

    /** Number of drops on the allocated run (0 if not a run). */
    public function stopCount(): int
    {
        return $this->allocatable instanceof OptimalPath ? $this->allocatable->stopCount() : 0;
    }
}
