<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Versioned rate card. Dates (effective_from/to) are stored and compared as
 * plain Y-m-d strings. A card referenced by any timesheet is never edited:
 * create a new version instead.
 */
class PartnerRateCard extends Model
{
    protected $fillable = [
        'delivery_partner_id',
        'hourly_rate_cents',
        'min_billable_minutes',
        'travel_start_minutes',
        'travel_end_minutes',
        'travel_counts_toward_minimum',
        'rounding_increment_minutes',
        'rounding_mode',
        'gst_rate',
        'billing_basis',
        'effective_from',
        'effective_to',
    ];

    protected $casts = [
        'hourly_rate_cents' => 'integer',
        'min_billable_minutes' => 'integer',
        'travel_start_minutes' => 'integer',
        'travel_end_minutes' => 'integer',
        'travel_counts_toward_minimum' => 'boolean',
        'rounding_increment_minutes' => 'integer',
        'gst_rate' => 'decimal:4',
    ];

    protected $attributes = [
        'travel_counts_toward_minimum' => false,
        'rounding_increment_minutes' => 15,
        'rounding_mode' => 'up',
        'gst_rate' => '0.1000',
        'billing_basis' => 'day',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(DeliveryPartner::class, 'delivery_partner_id');
    }

    public function timesheets(): HasMany
    {
        return $this->hasMany(DriverTimesheet::class);
    }

    public static function activeFor(int $partnerId, string $date): ?self
    {
        return static::query()
            ->where('delivery_partner_id', $partnerId)
            ->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /** True once any timesheet (including soft-deleted) uses this card. */
    public function isReferenced(): bool
    {
        return $this->timesheets()->withTrashed()->exists();
    }

    public function label(): string
    {
        $to = $this->effective_to ?: 'open';

        return sprintf('%s — $%s/h from %s to %s',
            $this->partner?->name ?? 'Partner',
            number_format($this->hourly_rate_cents / 100, 2),
            $this->effective_from,
            $to,
        );
    }
}
