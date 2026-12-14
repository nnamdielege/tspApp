<?php

namespace App\Exceptions;

use DomainException;

class NoActiveRateCardException extends DomainException
{
    public static function for(int $partnerId, string $date): self
    {
        return new self("No rate card is active for delivery partner #{$partnerId} on {$date}.");
    }
}
