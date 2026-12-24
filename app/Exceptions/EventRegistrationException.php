<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

class EventRegistrationException extends Exception implements ShouldntReport
{
    public int $status = 422;

    public static function closed(): self
    {
        return new self('Registration for this event is closed.');
    }

    public static function cancelled(): self
    {
        return new self('This occurrence of the event has been cancelled.');
    }

    public static function ended(): self
    {
        return new self('This event has already ended.');
    }

    public static function invalidResponse(): self
    {
        return new self('That is not a valid response for this event.');
    }

    public static function attendanceRecorded(): self
    {
        return new self('Attendance has already been recorded for this registration.');
    }
}
