<?php

namespace App\Models;

use App\Events\RunStarted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

class OptimalPath extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'employee_id',
        'optimal_path',
        'total_weight',
        'optimize_type',
        'status',
        'locations',
        'ordered_stops',
        'started_at',
        'completed_at',
        'route_notes',
    ];

    protected $casts = [
        'locations' => 'array',
        'ordered_stops' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function markAsStarted()
    {
        $this->update([
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        RunStarted::dispatch($this);
    }

    public function markAsCompleted()
    {
        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);
    }

    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /**
     * The stops to use for driver-facing display and status tracking:
     * ordered_stops when it has been populated, falling back to the
     * original locations otherwise. Both attributes are array-cast, so
     * no is_string/json_decode handling is needed here.
     */
    public function resolvedStops(): array
    {
        return !empty($this->ordered_stops) ? $this->ordered_stops : ($this->locations ?? []);
    }

    public function stopCount(): int
    {
        return count($this->resolvedStops());
    }

    public function timesheetAllocations(): MorphMany
    {
        return $this->morphMany(DriverTimesheetAllocation::class, 'allocatable');
    }

    /**
     * The run's work date: started_at, or created_at if not started, as a
     * Y-m-d date in the timesheets timezone (never the raw UTC date).
     */
    public function workDate(): string
    {
        $at = $this->started_at ?? $this->created_at;

        return $at ? $at->copy()->setTimezone(config('timesheets.timezone'))->toDateString() : '';
    }

    /**
     * Runs whose work date (see workDate()) falls within [$from, $to],
     * both Y-m-d dates in the timesheets timezone.
     */
    public function scopeWithWorkDateBetween(Builder $query, string $from, string $to): Builder
    {
        $tz = config('timesheets.timezone');
        $start = Carbon::parse($from, $tz)->startOfDay()->setTimezone(config('app.timezone'));
        $end = Carbon::parse($to, $tz)->endOfDay()->setTimezone(config('app.timezone'));

        return $query->whereRaw('COALESCE(started_at, created_at) BETWEEN ? AND ?', [
            $start->toDateTimeString(),
            $end->toDateTimeString(),
        ]);
    }
}
