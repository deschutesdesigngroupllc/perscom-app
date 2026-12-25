<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Jobs\Tenant;

use App\Jobs\Tenant\PostOrganizationNotification;
use App\Jobs\Tenant\SendUpcomingEventNotifications;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationInterval;
use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Schedule;
use App\Models\User;
use App\Notifications\Tenant\UpcomingEvent;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenant\TenantTestCase;

use function sprintf;

class SendUpcomingEventNotificationsTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Date::parse('2026-06-18 18:05:00'));
    }

    public function test_members_are_reminded_of_a_one_time_event(): void
    {
        Notification::fake();

        $member = $this->attending($this->event());

        (new SendUpcomingEventNotifications)->work();

        Notification::assertSentTo($member, UpcomingEvent::class);
    }

    public function test_members_are_reminded_of_the_upcoming_date_of_a_repeating_event(): void
    {
        Notification::fake();

        $member = $this->attending($this->weeklyEvent());

        (new SendUpcomingEventNotifications)->work();

        Notification::assertSentTo($member, function (UpcomingEvent $notification) use ($member): bool {
            $expected = sprintf('<t:%d:F>', Date::parse('2026-06-18 19:30:00')->getTimestamp());

            return data_get($notification->toDiscord($member)->embed, 'fields.0.value') === $expected;
        });
    }

    public function test_a_reminder_is_sent_once_when_the_job_runs_twice(): void
    {
        Notification::fake();

        $member = $this->attending($this->event());

        (new SendUpcomingEventNotifications)->work();
        (new SendUpcomingEventNotifications)->work();

        Notification::assertSentToTimes($member, UpcomingEvent::class);
    }

    public function test_reminders_due_in_a_later_hour_wait(): void
    {
        Notification::fake();

        $this->attending($this->event(['starts' => now()->addHours(5), 'ends' => now()->addHours(6)]));

        (new SendUpcomingEventNotifications)->work();

        Notification::assertNothingSent();
    }

    public function test_the_shared_channel_post_waits_for_the_reminder_time(): void
    {
        Queue::fake();

        $this->event(['notifications_channels' => [NotificationChannel::DISCORD_PUBLIC]]);

        (new SendUpcomingEventNotifications)->work();

        Queue::assertPushed(
            PostOrganizationNotification::class,
            fn (PostOrganizationNotification $job): bool => Date::parse($job->delay)->equalTo(
                Date::parse('2026-06-18 18:30:00'),
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function event(array $attributes = []): Event
    {
        return Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => Date::parse('2026-06-18 19:30:00'),
            'ends' => Date::parse('2026-06-18 20:30:00'),
            'registration_enabled' => true,
            'registration_deadline' => null,
            'notifications_enabled' => true,
            'notifications_interval' => [NotificationInterval::PT1H],
            'notifications_channels' => [NotificationChannel::MAIL],
            ...$attributes,
        ]);
    }

    protected function weeklyEvent(): Event
    {
        $start = Date::parse('2026-06-04 19:30:00');
        $event = $this->event(['repeats' => true, 'starts' => $start, 'ends' => $start->copy()->addHour()]);

        Schedule::factory()->for($event, 'repeatable')->createQuietly([
            'start' => $start,
            'duration' => 1,
            'frequency' => ScheduleFrequency::WEEKLY,
            'interval' => 1,
            'end_type' => ScheduleEndType::NEVER,
        ]);

        return $event;
    }

    protected function attending(Event $event): User
    {
        $member = User::factory()->createQuietly();

        EventRegistration::factory()->createQuietly([
            'event_id' => $event->getKey(),
            'user_id' => $member->getKey(),
            'status' => EventRegistrationStatus::GOING,
        ]);

        return $member;
    }
}
