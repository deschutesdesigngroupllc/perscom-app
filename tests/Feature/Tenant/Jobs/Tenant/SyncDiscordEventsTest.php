<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Jobs\Tenant;

use App\Jobs\Tenant\SyncDiscordEvent;
use App\Jobs\Tenant\SyncDiscordEvents;
use App\Models\DiscordEventPost;
use App\Models\Event;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class SyncDiscordEventsTest extends TenantTestCase
{
    use ConfiguresDiscord;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Date::parse('2026-06-18 12:00:00'));
        $this->connectDiscord(['event_channel' => 'chan-1']);
    }

    public function test_it_refreshes_a_post_when_check_in_opens(): void
    {
        $event = Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => now()->addMinutes(90),
            'ends' => now()->addHours(3),
        ]);
        DiscordEventPost::factory()->create(
            ['event_id' => $event->getKey(), 'starts' => $event->starts, 'ends' => $event->ends],
        );
        Queue::fake();

        (new SyncDiscordEvents)->work();

        Queue::assertPushed(SyncDiscordEvent::class, fn (SyncDiscordEvent $job): bool => $job->reason === 'opens'
            && Date::parse($job->delay)->equalTo(Date::parse('2026-06-18 12:30:05')));
    }

    public function test_an_event_whose_posted_date_moved_away_is_still_synced(): void
    {
        $event = Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => now()->addMonth(),
            'ends' => now()->addMonth()->addHour(),
        ]);
        DiscordEventPost::factory()->create(['event_id' => $event->getKey(), 'starts' => now()->addDays(2)]);
        Queue::fake();

        (new SyncDiscordEvents)->work();

        Queue::assertPushed(
            SyncDiscordEvent::class,
            fn (SyncDiscordEvent $job): bool => $job->eventId === $event->getKey() && $job->reason === 'hourly',
        );
    }

    public function test_it_is_routed_to_the_central_connection_when_tenancy_is_enabled(): void
    {
        Queue::fake();
        config(['tenancy.enabled' => true]);

        dispatch(new SyncDiscordEvents($this->tenant->getKey()));

        Queue::assertPushed(
            SyncDiscordEvents::class,
            fn (SyncDiscordEvents $job): bool => $job->queue === null
                && $job->connection === 'central'
                && $job->tenantKey === $this->tenant->getKey(),
        );
    }
}
