<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Actions\Integrations;

use App\Actions\Integrations\DisconnectDiscordServer;
use App\Models\DiscordEventPost;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class DisconnectDiscordServerTest extends TenantTestCase
{
    use ConfiguresDiscord;

    public function test_posts_are_removed_before_the_bot_leaves(): void
    {
        Http::fake(['discord.com/api/*' => Http::response(status: 204)]);
        DiscordEventPost::factory()->create(['channel_id' => 'chan-1', 'message_id' => 'message-1']);
        $this->connectDiscord(['event_channel' => 'chan-1', 'managed_roles' => ['rank:1' => 'role-1']]);

        DisconnectDiscordServer::handle();

        $this->assertSame([
            'https://discord.com/api/channels/chan-1/messages/message-1',
            'https://discord.com/api/users/@me/guilds/guild-1',
        ], Http::recorded()->map(fn (array $exchange): string => $exchange[0]->url())->all());
        $this->assertDatabaseEmpty('discord_event_posts');
        $this->assertSame(['discord_enabled' => false], resolve(IntegrationSettings::class)->discord_settings);
    }

    public function test_an_unreachable_discord_does_not_stop_the_disconnect(): void
    {
        Http::fake(['discord.com/api/*' => Http::failedConnection()]);
        DiscordEventPost::factory()->create();
        $this->connectDiscord(['event_channel' => 'chan-1']);

        DisconnectDiscordServer::handle();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
        $this->assertDatabaseEmpty('discord_event_posts');
    }
}
