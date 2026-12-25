<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Data\Events\OccurrenceData;
use App\Jobs\Tenant\PostOrganizationNotification;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationInterval;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use App\Notifications\Tenant\UpcomingEvent;
use App\Services\EventAttendanceService;
use App\Services\EventCalendarService;
use App\Services\EventOccurrenceService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Notification;
use Throwable;

use function in_array;

class SendUpcomingEventNotification
{
    /**
     * Remind members of the given occurrence, or of the event's next one.
     *
     * @throws Throwable
     */
    public static function handle(
        Event $event,
        NotificationInterval $interval,
        ?CarbonInterface $sendAt = null,
        ?OccurrenceData $occurrence = null,
    ): void {
        if (! self::canSendNotification($event, $occurrence)) {
            return;
        }

        $occurrence ??= self::upcomingOccurrence($event);

        Notification::send(
            self::recipients($event, $occurrence),
            new UpcomingEvent($event, $interval, $sendAt, $occurrence?->starts, $occurrence?->ends),
        );

        NotificationChannel::organizationWide($event->notifications_channels)->each(
            fn (NotificationChannel $channel): PendingDispatch => PostOrganizationNotification::dispatchAt(
                new UpcomingEvent($event, $interval, null, $occurrence?->starts, $occurrence?->ends),
                $channel,
                $sendAt,
            ),
        );
    }

    /**
     * Determine whether anyone would receive the reminder.
     *
     * A shared channel is reminded even when no one has responded yet.
     */
    public static function canSendNotification(Event $event, ?OccurrenceData $occurrence = null): bool
    {
        if (blank($event->notifications_channels)
|| blank($event->notifications_interval)
|| ! $event->notifications_enabled) {
            return false;
        }

        $event->loadMissing(['schedule']);

        if (! $occurrence instanceof OccurrenceData
&& filled($event->schedule)
&& ($event->schedule->has_passed || blank($event->schedule->next_occurrence))) {
            return false;
        }

        $occurrence ??= self::upcomingOccurrence($event);

        if (! $occurrence instanceof OccurrenceData || $occurrence->isCancelled()) {
            return false;
        }

        return NotificationChannel::organizationWide($event->notifications_channels)->isNotEmpty()
            || self::recipients($event, $occurrence)->isNotEmpty();
    }

    protected static function upcomingOccurrence(Event $event): ?OccurrenceData
    {
        return EventOccurrenceService::nearest($event, $event->schedule?->next_occurrence ?? $event->starts);
    }

    /**
     * The members whose effective response for the occurrence is Going or Maybe.
     *
     * A response made for the occurrence itself takes precedence over the member's series-wide one.
     *
     * @return Collection<int, User>
     */
    protected static function recipients(Event $event, ?OccurrenceData $occurrence): Collection
    {
        if (! $event->registration_enabled || ! $occurrence instanceof OccurrenceData || $occurrence->isCancelled()) {
            return new Collection;
        }

        $userIds = EventAttendanceService::registrationsFor($occurrence)
            ->filter(fn (EventRegistration $registration): bool => in_array($registration->status, EventCalendarService::NOTIFIED_RESPONSES, true))
            ->keys()
            ->all();

        return User::query()->whereKey($userIds)->get();
    }
}
