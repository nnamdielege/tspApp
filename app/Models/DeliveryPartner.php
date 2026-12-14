<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryPartner extends Model
{
    protected $fillable = ['name', 'abn', 'contact_email', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function rateCards(): HasMany
    {
        return $this->hasMany(PartnerRateCard::class)->orderByDesc('effective_from');
    }

    public function timesheets(): HasMany
    {
        return $this->hasMany(DriverTimesheet::class);
    }

    public function activeRateCardOn(string $date): ?PartnerRateCard
    {
        return PartnerRateCard::activeFor($this->id, $date);
    }
}
