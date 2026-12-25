<?php

declare(strict_types=1);

namespace App\Models\Enums;

use Filament\Support\Contracts\HasLabel;

enum DiscordPostType: string implements HasLabel
{
    case PROMOTION = 'promotion';
    case AWARD = 'award';
    case QUALIFICATION = 'qualification';
    case NEW_MEMBER = 'new_member';
    case ANNOUNCEMENT = 'announcement';

    public function getLabel(): string
    {
        return match ($this) {
            DiscordPostType::PROMOTION => 'Promotions',
            DiscordPostType::AWARD => 'Awards',
            DiscordPostType::QUALIFICATION => 'Qualifications',
            DiscordPostType::NEW_MEMBER => 'New Members',
            DiscordPostType::ANNOUNCEMENT => 'Announcements',
        };
    }
}
