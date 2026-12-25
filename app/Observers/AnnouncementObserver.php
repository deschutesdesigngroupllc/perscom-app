<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Announcement;
use App\Services\DiscordRecognitionService;

class AnnouncementObserver
{
    public function created(Announcement $announcement): void
    {
        DiscordRecognitionService::queue($announcement);
    }
}
