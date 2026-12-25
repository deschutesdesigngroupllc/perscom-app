<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Models\Event;
use App\Services\DiscordEventService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use JsonException;

use function sprintf;

class SyncDiscordEvent implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public int $uniqueFor = 7200;

    /**
     * @param  string  $reason  keeps a sync held for later from blocking one that is due now
     */
    public function __construct(public int $eventId, public string $reason = 'change')
    {
        $this->afterCommit = true;
    }

    public function uniqueId(): string
    {
        return sprintf('%s:%d:%s', tenant()?->getTenantKey() ?? 'central', $this->eventId, $this->reason);
    }

    /**
     * @throws ConnectionException
     * @throws JsonException
     */
    public function handle(): void
    {
        $event = Event::query()->find($this->eventId);

        if ($event instanceof Event) {
            DiscordEventService::sync($event);
        }
    }
}
