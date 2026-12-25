<?php

declare(strict_types=1);

namespace App\Models\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RollState: string implements HasColor, HasLabel
{
    case PRESENT = 'present';
    case EXCUSED = 'excused';
    case ABSENT = 'absent';

    public function getLabel(): string
    {
        return match ($this) {
            RollState::PRESENT => 'Present',
            RollState::EXCUSED => 'Excused',
            RollState::ABSENT => 'Absent',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            RollState::PRESENT => 'success',
            RollState::EXCUSED => 'warning',
            RollState::ABSENT => 'danger',
        };
    }

    /**
     * Get the event attendance the roll state is recorded as.
     */
    public function attendance(): EventRegistrationStatus
    {
        return match ($this) {
            RollState::PRESENT => EventRegistrationStatus::ATTENDED,
            RollState::EXCUSED => EventRegistrationStatus::EXCUSED,
            RollState::ABSENT => EventRegistrationStatus::NO_SHOW,
        };
    }
}
