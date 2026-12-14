<?php

namespace App\Exceptions;

use DomainException;

class TimesheetLockedException extends DomainException
{
    public function __construct(string $message = 'This timesheet is approved or invoiced and is locked. An admin must revert it to draft first.')
    {
        parent::__construct($message);
    }
}
