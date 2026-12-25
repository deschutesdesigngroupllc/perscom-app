<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Tenancy\DispatchTenantJob;
use App\Jobs\Tenant\SyncDiscordEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Description('Post upcoming events to Discord and keep their posts up to date.')]
#[Signature('perscom:discord-sync-events')]
class SyncDiscordEventsCommand extends Command
{
    /**
     * @throws Throwable
     */
    public function handle(): int
    {
        DispatchTenantJob::for(SyncDiscordEvents::class, name: 'Sync Discord Events');

        $this->components->info('The Discord event jobs have been dispatched.');

        return static::SUCCESS;
    }
}
