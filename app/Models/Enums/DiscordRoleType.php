<?php

declare(strict_types=1);

namespace App\Models\Enums;

use Filament\Support\Contracts\HasLabel;

enum DiscordRoleType: string implements HasLabel
{
    case POSITION = 'position';
    case SPECIALTY = 'specialty';
    case STATUS = 'status';
    case QUALIFICATION = 'qualification';

    public function getLabel(): string
    {
        return match ($this) {
            DiscordRoleType::POSITION => 'Position',
            DiscordRoleType::SPECIALTY => 'Specialty',
            DiscordRoleType::STATUS => 'Status',
            DiscordRoleType::QUALIFICATION => 'Qualifications',
        };
    }
}
