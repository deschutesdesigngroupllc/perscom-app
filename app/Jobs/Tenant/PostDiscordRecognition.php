<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Models\Announcement;
use App\Models\AwardRecord;
use App\Models\QualificationRecord;
use App\Models\RankRecord;
use App\Models\User;
use App\Services\DiscordRecognitionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;

class PostDiscordRecognition implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public RankRecord|AwardRecord|QualificationRecord|User|Announcement $model)
    {
        $this->afterCommit = true;
    }

    /**
     * @throws ConnectionException
     */
    public function handle(): void
    {
        DiscordRecognitionService::post($this->model);
    }
}
