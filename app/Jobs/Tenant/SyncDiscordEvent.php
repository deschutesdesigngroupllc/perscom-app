<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Models\Event;
use App\Services\DiscordEventService;
use App\Support\TenantKey;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use JsonException;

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
        return TenantKey::make('discord-event-sync', $this->eventId, $this->reason);
    }

    /**
     * @throws ConnectionException when Discord cannot be reached
     * @throws JsonException when a message cannot be encoded
     * @throws LockTimeoutException when another sync of the event runs too long
     */
    public function handle(): void
    {
        $event = Event::query()->find($this->eventId);

        if ($event instanceof Event) {
            DiscordEventService::sync($event);
        }
    }
}
