<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Clusters\Integrations\Pages;

use App\Filament\App\Clusters\Integrations\Pages\ConnectedServices;
use App\Jobs\Tenant\SyncDiscordMember;
use App\Models\Form;
use App\Models\Status;
use App\Models\User;
use App\Services\DiscordFormService;
use App\Settings\IntegrationSettings;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;

class ConnectedServicesTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.discord.client_id' => 'client',
            'services.discord.client_secret' => 'secret',
            'services.discord.token' => 'bot-token',
            'services.slack.client_id' => 'client',
            'services.slack.client_secret' => 'secret',
        ]);

        $admin = User::factory()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);

        Http::fake([
            'discord.com/api/guilds/*/channels' => Http::response([['id' => 'chan-1', 'name' => 'announcements', 'type' => 0]]),
            'slack.com/api/conversations.list*' => Http::response(['ok' => true, 'channels' => [['id' => 'C1', 'name' => 'general']]]),
        ]);
    }

    public function test_it_shows_the_connected_server_and_workspace(): void
    {
        $this->connect();

        Livewire::test(ConnectedServices::class)
            ->assertOk()
            ->assertSee('5th SFG Discord')
            ->assertSee('5th SFG Slack')
            ->assertSee('/profile · /roster · /events · /rsvp · /form · /link');
    }

    public function test_discord_is_not_offered_without_a_bot_token(): void
    {
        Livewire::test(ConnectedServices::class)
            ->assertSee('Connecting adds the PERSCOM bot to your community server.');

        config(['services.discord.token' => null]);

        Livewire::test(ConnectedServices::class)
            ->assertOk()
            ->assertDontSee('Connecting adds the PERSCOM bot to your community server.');
    }

    public function test_it_does_not_list_servers_the_organization_has_not_connected(): void
    {
        Livewire::test(ConnectedServices::class)
            ->assertOk()
            ->assertSee('Not connected')
            ->assertSee('Connect Server')
            ->assertFormFieldHidden('discord_settings.discord_channel');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'users/@me/guilds'));
    }

    public function test_saving_keeps_connection_details_and_queues_a_sync_when_role_sync_is_turned_on(): void
    {
        Queue::fake();

        $this->connect();

        $linked = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);

        Livewire::test(ConnectedServices::class)
            ->fillForm([
                'discord_settings.discord_channel' => 'chan-1',
                'discord_settings.sync_roles' => true,
                'slack_settings.slack_channel' => 'C1',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = resolve(IntegrationSettings::class);
        $settings->refresh();

        $this->assertSame('guild-1', data_get($settings->discord_settings, 'discord_server'));
        $this->assertSame(['rank:1' => 'role-1'], data_get($settings->discord_settings, 'managed_roles'));
        $this->assertSame('chan-1', data_get($settings->discord_settings, 'discord_channel'));
        $this->assertSame('xoxb-test', Crypt::decryptString((string) data_get($settings->slack_settings, 'bot_token')));
        $this->assertSame('C1', data_get($settings->slack_settings, 'slack_channel'));

        Queue::assertPushed(SyncDiscordMember::class, fn (SyncDiscordMember $job): bool => $job->userId === $linked->getKey());
    }

    public function test_forms_events_and_news_channels_are_saved(): void
    {
        $this->connect();
        $form = Form::factory()->createQuietly(['is_public' => true]);
        $status = Status::factory()->createQuietly();

        Livewire::test(ConnectedServices::class)
            ->fillForm([
                'discord_settings.event_channel' => 'chan-1',
                'discord_settings.sync_events' => true,
                'discord_settings.forms' => [[
                    'form_id' => $form->getKey(),
                    'channel' => 'chan-1',
                    'approved_status' => $status->getKey(),
                    'declined_status' => null,
                    'invite' => true,
                ]],
                'discord_settings.channel_routes' => [
                    ['channel' => 'chan-1', 'types' => ['promotion'], 'unit_id' => null],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = resolve(IntegrationSettings::class);
        $settings->refresh();

        $this->assertSame('chan-1', data_get($settings->discord_settings, 'event_channel'));
        $this->assertEquals($form->getKey(), data_get($settings->discord_settings, 'forms.0.form_id'));
        $this->assertTrue(data_get($settings->discord_settings, 'forms.0.invite'));
        $this->assertSame(['promotion'], data_get($settings->discord_settings, 'channel_routes.0.types'));
        $this->assertTrue(
            DiscordFormService::available(null)->contains(fn (Form $offered): bool => $offered->is($form)),
        );
    }

    public function test_switching_discord_off_keeps_its_setup(): void
    {
        $this->connect();
        $settings = resolve(IntegrationSettings::class);
        $settings->discord_settings = [...$settings->discord_settings, 'event_channel' => 'chan-1'];
        $settings->save();

        Livewire::test(ConnectedServices::class)
            ->fillForm(['discord_settings.discord_enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings->refresh();

        $this->assertFalse(data_get($settings->discord_settings, 'discord_enabled'));
        $this->assertSame('chan-1', data_get($settings->discord_settings, 'event_channel'));
    }

    public function test_one_status_cannot_mean_both_approved_and_declined(): void
    {
        $this->connect();
        $status = Status::factory()->createQuietly();

        Livewire::test(ConnectedServices::class)
            ->fillForm(['discord_settings.forms' => [[
                'form_id' => Form::factory()->createQuietly()->getKey(),
                'approved_status' => $status->getKey(),
                'declined_status' => $status->getKey(),
            ]]])
            ->call('save')
            ->assertHasFormErrors();
    }

    protected function connect(): void
    {
        $settings = resolve(IntegrationSettings::class);
        $settings->discord_settings = [
            'discord_enabled' => true,
            'discord_server' => 'guild-1',
            'discord_server_name' => '5th SFG Discord',
            'managed_roles' => ['rank:1' => 'role-1'],
        ];
        $settings->slack_settings = [
            'slack_enabled' => true,
            'team_id' => 'T1',
            'team_name' => '5th SFG Slack',
            'bot_token' => Crypt::encryptString('xoxb-test'),
        ];
        $settings->save();
    }
}
