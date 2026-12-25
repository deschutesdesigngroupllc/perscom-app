<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Models\User;
use App\Services\DiscordRoleSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;

class RemoveDiscordRoles implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public string $discordUserId)
    {
        $this->afterCommit = true;
    }

    /**
     * Queue the cleanup when PERSCOM has given out roles.
     */
    public static function dispatchFor(string $discordUserId): void
    {
        if (DiscordRoleSyncService::hasManagedRoles()) {
            dispatch(new self($discordUserId));
        }
    }

    /**
     * @throws ConnectionException
     */
    public function handle(): void
    {
        if (User::query()->linkedToDiscord($this->discordUserId)->exists()) {
            return;
        }

        DiscordRoleSyncService::clear($this->discordUserId);
    }
}
