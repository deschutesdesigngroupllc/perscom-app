<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Services\DiscordEventService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;

class RemoveDiscordEventPost implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public ?string $channelId, public ?string $messageId, public ?string $scheduledEventId)
    {
        $this->afterCommit = true;
    }

    /**
     * @throws ConnectionException
     */
    public function handle(): void
    {
        DiscordEventService::remove($this->channelId, $this->messageId, $this->scheduledEventId);
    }
}
