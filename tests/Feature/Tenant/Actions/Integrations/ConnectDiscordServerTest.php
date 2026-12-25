<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Actions\Integrations;

use App\Actions\Integrations\ConnectDiscordServer;
use App\Models\DiscordEventPost;
use App\Models\Event;
use App\Services\DiscordEventService;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class ConnectDiscordServerTest extends TenantTestCase
{
    use ConfiguresDiscord;

    public function test_changing_servers_takes_the_posts_out_of_the_old_one(): void
    {
        $this->fakeDiscord();
        DiscordEventPost::factory()->create(
            ['channel_id' => 'chan-1', 'message_id' => 'message-1', 'scheduled_event_id' => 'scheduled-1'],
        );
        $this->connectDiscord(['event_channel' => 'chan-1']);

        ConnectDiscordServer::handle('guild-2', 'New Server');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && Str::endsWith($request->url(), 'channels/chan-1/messages/message-1'));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && Str::endsWith($request->url(), 'guilds/guild-1/scheduled-events/scheduled-1'));
        $this->assertDatabaseEmpty('discord_event_posts');
    }

    public function test_a_posted_date_is_posted_again_in_the_new_server(): void
    {
        $this->fakeDiscord();
        $this->connectDiscord(['event_channel' => 'chan-1']);
        $event = Event::factory()->createQuietly(
            ['all_day' => false, 'starts' => now()->addDay(), 'ends' => now()->addDay()->addHour()],
        );
        DiscordEventService::sync($event);

        ConnectDiscordServer::handle('guild-2', 'New Server');
        $this->connectDiscord(['discord_server' => 'guild-2', 'event_channel' => 'chan-2']);
        DiscordEventService::sync($event);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && Str::endsWith($request->url(), 'channels/chan-2/messages'));
    }

    public function test_approving_the_bot_again_in_the_same_server_keeps_the_posts(): void
    {
        DiscordEventPost::factory()->create();
        $this->connectDiscord(['event_channel' => 'chan-1']);

        ConnectDiscordServer::handle('guild-1', 'Same Server');

        $this->assertDatabaseCount('discord_event_posts', 1);
        $this->assertSame('chan-1', data_get(resolve(IntegrationSettings::class)->discord_settings, 'event_channel'));
    }

    protected function fakeDiscord(): void
    {
        Http::fake(['discord.com/api/*' => Http::response(['id' => 'message-1'])]);
    }
}
