<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Actions\Messages;

use App\Actions\Messages\SendMessage;
use App\Jobs\Tenant\PostOrganizationNotification;
use App\Models\Enums\NotificationChannel;
use App\Models\Message;
use App\Models\User;
use App\Notifications\Tenant\NewMessage;
use Generator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use NotificationChannels\Discord\Discord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class SendMessageTest extends TenantTestCase
{
    use ConfiguresDiscord;

    public static function discordStates(): Generator
    {
        yield 'discord on' => [true, 1];
        yield 'discord off' => [false, 0];
    }

    public function test_it_sends_the_notification_to_all_users_when_no_recipients_are_set(): void
    {
        Notification::fake();

        $users = User::factory()->count(2)->createQuietly();

        $message = Message::factory()->createQuietly([
            'channels' => [NotificationChannel::DATABASE],
            'recipients' => null,
        ]);

        SendMessage::handle($message);

        foreach ($users as $user) {
            Notification::assertSentTo($user, NewMessage::class);
        }
    }

    public function test_it_does_not_send_when_the_message_has_no_channels(): void
    {
        Notification::fake();

        User::factory()->createQuietly();

        $message = Message::factory()->createQuietly([
            'channels' => null,
            'recipients' => null,
        ]);

        SendMessage::handle($message);

        Notification::assertNothingSent();
    }

    public function test_it_also_dispatches_to_the_discord_public_channel_when_selected(): void
    {
        Notification::fake();

        User::factory()->createQuietly();

        $message = Message::factory()->createQuietly([
            'channels' => [NotificationChannel::DISCORD_PUBLIC],
            'recipients' => null,
        ]);

        SendMessage::handle($message);

        Notification::assertSentTo(User::first(), NewMessage::class);
    }

    #[DataProvider('discordStates')]
    public function test_it_posts_to_the_public_discord_channel_only_while_discord_is_on(
        bool $enabled,
        int $posts,
    ): void {
        $this->connectDiscord(['discord_enabled' => $enabled, 'discord_channel' => 'channel-1']);
        $this->mock(Discord::class)->shouldReceive('send')->times($posts)->andReturn([]);

        User::factory()->createQuietly();

        $message = Message::factory()->createQuietly([
            'channels' => [NotificationChannel::DISCORD_PUBLIC],
            'recipients' => null,
            'send_at' => null,
        ]);

        SendMessage::handle($message);
    }

    public function test_a_scheduled_message_waits_to_post_to_the_shared_channel(): void
    {
        Queue::fake();
        $this->freezeSecond();

        $message = Message::factory()->createQuietly([
            'channels' => [NotificationChannel::DISCORD_PUBLIC],
            'recipients' => null,
        ]);

        SendMessage::handle($message, now()->addHours(3));

        Queue::assertPushed(
            PostOrganizationNotification::class,
            fn (PostOrganizationNotification $job): bool => Date::parse($job->delay)->equalTo(now()->addHours(3)),
        );
    }

    public function test_can_send_notification_returns_false_without_channels(): void
    {
        $message = Message::factory()->createQuietly([
            'channels' => null,
        ]);

        $this->assertFalse(SendMessage::canSendNotification($message));
    }

    public function test_can_send_notification_returns_true_with_channels(): void
    {
        $message = Message::factory()->createQuietly([
            'channels' => [NotificationChannel::DATABASE],
        ]);

        $this->assertTrue(SendMessage::canSendNotification($message));
    }
}
