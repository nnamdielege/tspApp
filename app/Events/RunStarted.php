<?php

namespace App\Events;

use App\Models\OptimalPath;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Fired by OptimalPath::markAsStarted(). */
class RunStarted
{
    use Dispatchable, SerializesModels;

    public function __construct(public OptimalPath $run)
    {
    }
}
