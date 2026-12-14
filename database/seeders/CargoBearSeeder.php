<?php

namespace Database\Seeders;

use App\Models\DeliveryPartner;
use App\Models\PartnerRateCard;
use Illuminate\Database\Seeder;

/**
 * Idempotent: safe to run more than once.
 *   php artisan db:seed --class=CargoBearSeeder
 */
class CargoBearSeeder extends Seeder
{
    public function run(): void
    {
        $partner = DeliveryPartner::firstOrCreate(
            ['name' => 'Cargo Bear'],
            ['is_active' => true],
        );

        if ($partner->rateCards()->exists()) {
            return;
        }

        $partner->rateCards()->create([
            'hourly_rate_cents' => 4850,
            'min_billable_minutes' => 240,
            'travel_start_minutes' => 60,
            'travel_end_minutes' => 60,
            'travel_counts_toward_minimum' => false,
            'rounding_increment_minutes' => 15,
            'rounding_mode' => 'up',
            'gst_rate' => '0.1000',
            'billing_basis' => 'day',
            'effective_from' => now(config('timesheets.timezone'))->toDateString(),
            'effective_to' => null,
        ]);
    }
}
