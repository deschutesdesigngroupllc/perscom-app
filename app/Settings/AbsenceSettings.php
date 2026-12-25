<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class AbsenceSettings extends Settings
{
    public bool $notify_absent_member;

    public ?int $consecutive_absence_threshold;

    public bool $notify_leadership;

    public ?int $status_id;

    public static function group(): string
    {
        return 'absence';
    }

    /**
     * Get the consecutive absences that escalate, or null when it is off.
     */
    public function threshold(): ?int
    {
        return (int) $this->consecutive_absence_threshold > 0 ? $this->consecutive_absence_threshold : null;
    }
}
