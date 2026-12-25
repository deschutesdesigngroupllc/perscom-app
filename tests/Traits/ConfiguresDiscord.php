<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Settings\IntegrationSettings;

trait ConfiguresDiscord
{
    /**
     * Connect a Discord server with the given settings.
     *
     * @param  array<string, mixed>  $settings
     */
    protected function connectDiscord(array $settings = []): void
    {
        $integration = resolve(IntegrationSettings::class);
        $integration->discord_settings = ['discord_enabled' => true, 'discord_server' => 'guild-1', ...$settings];
        $integration->save();
    }
}
