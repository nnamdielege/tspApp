<?php

namespace App\Exceptions;

use App\Models\DeliveryPartner;
use DomainException;
use Illuminate\Support\Carbon;

class NoActiveRateCardException extends DomainException
{
    public function __construct(public readonly int $partnerId, public readonly string $date)
    {
        parent::__construct("No rate card is active for delivery partner #{$partnerId} on {$date}.");
    }

    public static function for(int $partnerId, string $date): self
    {
        return new self($partnerId, $date);
    }

    /** "No Cargo Bear rate card covers 10 Nov 2026" */
    public static function describe(int $partnerId, string $date): string
    {
        $name = DeliveryPartner::whereKey($partnerId)->value('name') ?? 'partner';

        return "No {$name} rate card covers ".Carbon::parse($date)->format('j M Y');
    }

    public static function rateCardsUrl(int $partnerId): string
    {
        return route('timesheets.rate-cards.index').'#partner-'.$partnerId;
    }
}
