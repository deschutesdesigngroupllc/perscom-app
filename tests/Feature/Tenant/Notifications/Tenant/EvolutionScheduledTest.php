<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Mail\Tenant\EvolutionScheduledMail;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Channels\SlackPublicChannel;
use App\Notifications\Tenant\EvolutionScheduled;
use App\Services\UserSettingsService;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Tenant\TenantTestCase;

class EvolutionScheduledTest extends TenantTestCase
{
    public function test_members_can_manage_the_notification(): void
    {
        $this->assertInstanceOf(NotificationCanBeManaged::class, new EvolutionScheduled($this->evolution()));
        $this->assertSame('Scheduled Evolutions', EvolutionScheduled::notificationTitle());
    }

    public function test_it_reaches_a_member_in_the_dashboard_and_by_email_but_not_organization_channels(): void
    {
        $channels = new EvolutionScheduled($this->evolution())->via(User::factory()->createQuietly());

        $this->assertEqualsCanonicalizing(['broadcast', 'database', 'mail'], $channels);
    }

    public function test_messages_show_the_start_in_the_members_timezone(): void
    {
        $user = User::factory()->createQuietly();
        UserSettingsService::save('timezone', 'America/New_York', $user);

        $notification = new EvolutionScheduled($this->evolution());
        $database = $notification->toDatabase($user);

        $this->assertSame('Evolution Scheduled - Range Day', $database['title']);
        $this->assertStringContainsString('Thu, Jun 11, 2026 at 4:00 PM', $database['body']);

        $mail = $notification->toMail($user);

        $this->assertInstanceOf(EvolutionScheduledMail::class, $mail);
        $mail->assertHasSubject('Evolution scheduled: Range Day on Thu, Jun 11, 2026 at 4:00 PM');
        $mail->assertSeeInHtml('Qualify every member on the service rifle.');
        $mail->assertSeeInHtml('Alpha Company');
    }

    public function test_it_builds_a_discord_embed_naming_the_participating_units(): void
    {
        $message = new EvolutionScheduled($this->evolution())->toDiscord(User::factory()->createQuietly());

        $this->assertSame('', $message->body);
        $this->assertSame('Evolution Scheduled - Range Day', $message->embed['title']);
        $this->assertArrayHasKey('url', $message->embed);
        $fields = $message->embed['fields'];
        $this->assertContains(['name' => 'Units', 'value' => 'Alpha Company', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Location', 'value' => 'Range 4', 'inline' => true], $fields);
    }

    public function test_it_posts_to_the_connected_slack_channel(): void
    {
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

        $settings = resolve(IntegrationSettings::class);
        $settings->slack_settings = [
            'slack_enabled' => true,
            'bot_token' => Crypt::encryptString('xoxb-test'),
            'slack_channel' => 'C1',
        ];
        $settings->save();

        $sent = new SlackPublicChannel()->send(
            User::factory()->createQuietly(),
            new EvolutionScheduled($this->evolution()),
        );

        $this->assertTrue($sent);
        Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C1'
            && Str::contains($request->body(), 'Evolution Scheduled - Range Day'));
    }

    private function evolution(): Evolution
    {
        $starts = Date::parse('2026-06-11 20:00:00');

        return Evolution::factory()
            ->for(Event::factory()->state([
                'name' => 'Range Day',
                'location' => 'Range 4',
                'all_day' => false,
                'starts' => $starts,
                'ends' => $starts->copy()->addHours(2),
            ]))
            ->forUnits(Unit::factory()->createQuietly(['name' => 'Alpha Company']))
            ->createQuietly(['objective' => 'Qualify every member on the service rifle.']);
    }
}
