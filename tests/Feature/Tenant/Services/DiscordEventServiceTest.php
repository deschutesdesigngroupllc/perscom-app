<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Jobs\Tenant\RemoveDiscordEventPost;
use App\Jobs\Tenant\SyncDiscordEvent;
use App\Jobs\Tenant\SyncDiscordEvents;
use App\Models\DiscordEventPost;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Schedule;
use App\Models\User;
use App\Services\DiscordEventService;
use App\Services\EventCalendarService;
use App\Services\EventOccurrenceService;
use Generator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class DiscordEventServiceTest extends TenantTestCase
{
    use ConfiguresDiscord;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Date::parse('2026-06-18 12:00:00'));
        $this->connectDiscord(['event_channel' => 'chan-1']);
    }

    public static function switchedOff(): Generator
    {
        yield 'no channel chosen' => [['event_channel' => null]];
        yield 'server events turned off' => [['sync_events' => false]];
        yield 'discord turned off' => [['event_channel' => 'chan-1', 'discord_enabled' => false]];
    }

    public function test_an_event_is_posted_with_rsvp_buttons_and_who_is_going(): void
    {
        $this->fakeDiscord();
        $event = $this->event();
        $this->respond($event, 'Jane Doe', EventRegistrationStatus::GOING);

        DiscordEventService::sync($event);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), 'channels/chan-1/messages')
            && data_get($request->data(), 'embeds.0.title') === 'Ladder Drill'
            && str_contains((string) json_encode(data_get($request->data(), 'embeds.0.fields')), 'Jane Doe')
            && data_get($request->data(), 'components.0.components.*.label') === ['Going', 'Maybe', "Can't Go"]);

        $this->assertDatabaseHas('discord_event_posts', ['event_id' => $event->getKey(), 'message_id' => 'message-1']);
    }

    public function test_the_post_is_edited_rather_than_repeated_when_a_response_changes(): void
    {
        $this->fakeDiscord();
        $event = $this->event();

        DiscordEventService::sync($event);
        $this->respond($event, 'Jane Doe', EventRegistrationStatus::GOING);
        DiscordEventService::sync($event);
        DiscordEventService::sync($event);

        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH'));
    }

    public function test_dates_more_than_a_week_away_wait(): void
    {
        $this->fakeDiscord();

        DiscordEventService::sync(
            $this->event(['starts' => now()->addDays(9), 'ends' => now()->addDays(9)->addHour()]),
        );

        Http::assertNothingSent();
    }

    public function test_a_moved_event_keeps_its_post(): void
    {
        $this->fakeDiscord();
        $event = $this->event();
        DiscordEventService::sync($event);

        $event->updateQuietly(['starts' => now()->addDays(2), 'ends' => now()->addDays(2)->addHour()]);
        DiscordEventService::sync($event->fresh());

        $this->assertDatabaseCount('discord_event_posts', 1);
        $this->assertTrue(DiscordEventPost::query()->sole()->starts->equalTo(now()->addDays(2)));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'));
    }

    public function test_a_cancelled_date_loses_its_buttons(): void
    {
        $this->fakeDiscord();
        $event = $this->weeklyEvent();
        DiscordEventService::sync($event);

        EventCalendarService::cancel(EventOccurrenceService::nearest($event), 'Severe weather');
        DiscordEventService::sync($event);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && data_get($request->data(), 'embeds.0.title') === 'Cancelled: Ladder Drill'
            && data_get($request->data(), 'components') === []);
    }

    public function test_members_who_checked_in_are_listed_apart_from_those_going(): void
    {
        $event = $this->event();
        $this->respond($event, 'Jane Doe', EventRegistrationStatus::ATTENDED);
        $this->respond($event, 'John Roe', EventRegistrationStatus::GOING);

        $fields = collect(DiscordEventService::message(EventOccurrenceService::nearest($event))['embeds'][0]['fields'])
            ->pluck('value', 'name');

        $this->assertSame('Jane Doe', $fields->get('Checked In (1)'));
        $this->assertSame('John Roe', $fields->get('Going (1)'));
    }

    public function test_the_post_links_to_its_own_date(): void
    {
        $occurrence = EventOccurrenceService::nearest($this->event());

        parse_str(
            (string) parse_url(
                (string) data_get(DiscordEventService::message($occurrence), 'embeds.0.url'),
                PHP_URL_QUERY,
            ),
            $query,
        );

        $this->assertSame((string) $occurrence->starts->getTimestamp(), $query['occurrence'] ?? null);
    }

    public function test_check_in_is_offered_only_while_it_is_open(): void
    {
        $event = $this->event(['starts' => now()->addHours(3), 'ends' => now()->addHours(4)]);
        $occurrence = EventOccurrenceService::nearest($event);

        $this->assertNotContains('Check In', $this->buttonLabels($occurrence));

        $this->travelTo($occurrence->starts->copy()->subMinutes(30));

        $this->assertContains('Check In', $this->buttonLabels($occurrence));
    }

    public function test_events_are_added_to_the_servers_own_event_list(): void
    {
        $this->connectDiscord(['sync_events' => true]);
        $this->fakeDiscord();

        DiscordEventService::sync($this->event(['location' => null]));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with(
            $request->url(),
            'guilds/guild-1/scheduled-events',
        )
            && $request['name'] === 'Ladder Drill'
            && $request['entity_type'] === 3
            && data_get($request->data(), 'entity_metadata.location') === 'See event details');
    }

    public function test_an_rsvp_queues_one_refresh(): void
    {
        Queue::fake();
        $event = $this->event();

        EventRegistration::factory()->create(
            ['event_id' => $event->getKey(), 'status' => EventRegistrationStatus::GOING],
        );

        Queue::assertPushed(
            SyncDiscordEvent::class,
            fn (SyncDiscordEvent $job): bool => $job->eventId === $event->getKey(),
        );
    }

    public function test_deleting_an_event_removes_its_post(): void
    {
        $event = $this->event();
        DiscordEventPost::factory()->create(
            ['event_id' => $event->getKey(), 'channel_id' => 'chan-1', 'message_id' => 'message-1'],
        );
        Queue::fake();

        $event->delete();

        Queue::assertPushed(
            RemoveDiscordEventPost::class,
            fn (RemoveDiscordEventPost $job): bool => $job->messageId === 'message-1',
        );
    }

    public function test_the_hourly_job_refreshes_a_post_when_check_in_opens(): void
    {
        $event = $this->event(['starts' => now()->addMinutes(90), 'ends' => now()->addHours(3)]);
        DiscordEventPost::factory()->create(
            ['event_id' => $event->getKey(), 'starts' => $event->starts, 'ends' => $event->ends],
        );
        Queue::fake();

        (new SyncDiscordEvents)->work();

        Queue::assertPushed(SyncDiscordEvent::class, fn (SyncDiscordEvent $job): bool => $job->reason === 'opens'
            && Date::parse($job->delay)->equalTo(Date::parse('2026-06-18 12:30:05')));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('switchedOff')]
    public function test_nothing_is_queued_when_event_posts_are_off(array $settings): void
    {
        $this->connectDiscord($settings);
        Queue::fake();

        DiscordEventService::queue($this->event());

        Queue::assertNotPushed(SyncDiscordEvent::class);
    }

    protected function fakeDiscord(): void
    {
        Http::fake([
            'discord.com/api/channels/*' => Http::response(['id' => 'message-1']),
            'discord.com/api/guilds/*/scheduled-events*' => Http::response(['id' => 'scheduled-1']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function event(array $attributes = []): Event
    {
        return Event::factory()->createQuietly([
            'name' => 'Ladder Drill',
            'all_day' => false,
            'starts' => now()->addDay(),
            'ends' => now()->addDay()->addHour(),
            'registration_enabled' => true,
            'registration_deadline' => null,
            ...$attributes,
        ]);
    }

    protected function weeklyEvent(): Event
    {
        $start = Date::parse('2026-06-05 20:00:00');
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

    protected function respond(Event $event, string $name, EventRegistrationStatus $status): void
    {
        EventRegistration::factory()->createQuietly([
            'event_id' => $event->getKey(),
            'user_id' => User::factory()->createQuietly(['name' => $name])->getKey(),
            'status' => $status,
        ]);
    }

    /**
     * @return array<int, string>
     */
    protected function buttonLabels(mixed $occurrence): array
    {
        return collect(DiscordEventService::message($occurrence)['components'])
            ->flatMap(fn (array $row): array => $row['components'])
            ->pluck('label')
            ->all();
    }
}
