<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Contracts\RunsPerTenant;
use App\Data\Events\OccurrenceData;
use App\Jobs\Concerns\RunsForTenant;
use App\Models\DiscordEventPost;
use App\Services\DiscordEventService;
use App\Services\EventAttendanceService;
use App\Services\EventOccurrenceService;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

class SyncDiscordEvents implements RunsPerTenant, ShouldQueue
{
    use Batchable;
    use InteractsWithQueue;
    use Queueable;
    use RunsForTenant;

    public function __construct(public ?int $tenantKey = null)
    {
        $this->configureForTenancy();
    }

    /**
     * Post dates now within a week and refresh changing buttons.
     *
     * Runs hourly.
     */
    public function work(): void
    {
        if (! DiscordEventService::isEnabled()) {
            return;
        }

        EventOccurrenceService::between(now(), now()->addDays(DiscordEventService::POST_DAYS_AHEAD))
            ->map(fn (OccurrenceData $occurrence): int => (int) $occurrence->event->getKey())
            ->unique()
            ->each(fn (int $eventId): mixed => dispatch(new SyncDiscordEvent($eventId, 'hourly')));

        $this->refreshWhenCheckInChanges();
    }

    /**
     * Queue a refresh for when check-in opens or closes this hour.
     */
    protected function refreshWhenCheckInChanges(): void
    {
        $grace = EventAttendanceService::CHECK_IN_GRACE_MINUTES;

        DiscordEventPost::query()
            ->where('starts', '>=', now()->subDays(DiscordEventService::KEEP_DAYS_AFTER))
            ->where('starts', '<=', now()->addHours(3))
            ->each(function (DiscordEventPost $post) use ($grace): void {
                collect([
                    'opens' => $post->starts->copy()->subMinutes($grace),
                    'closes' => $post->ends?->copy()->addMinutes($grace),
                ])
                    ->filter(
                        fn (?Carbon $at): bool => $at?->isBetween(now()->startOfHour(), now()->endOfHour()) ?? false,
                    )
                    ->each(fn (Carbon $at, string $reason): mixed => dispatch(
                        new SyncDiscordEvent($post->event_id, $reason),
                    )
                        ->delay($at->copy()->addSeconds(5)));
            });
    }
}
