<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Actions\Events\SendUpcomingEventNotification;
use App\Contracts\RunsPerTenant;
use App\Data\Events\OccurrenceData;
use App\Jobs\Concerns\RunsForTenant;
use App\Models\Enums\NotificationInterval;
use App\Models\Event;
use App\Services\EventOccurrenceService;
use DateInterval;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

use function in_array;
use function sprintf;

class SendUpcomingEventNotifications implements RunsPerTenant, ShouldQueue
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
     * Queue the reminders that fall due in the current hour.
     *
     * Runs hourly. Each reminder is claimed before it is queued, so a repeated run sends nothing twice.
     *
     * @throws Throwable
     */
    public function work(): void
    {
        $from = now()->startOfHour();
        $to = now()->endOfHour();

        collect(NotificationInterval::cases())->each(function (NotificationInterval $interval) use ($from, $to): void {
            $length = new DateInterval(Str::upper($interval->value));

            EventOccurrenceService::between($from->copy()->add($length), $to->copy()->add($length), self::remindable())
                ->filter(fn (OccurrenceData $occurrence): bool => in_array(
                    $interval->value,
                    (array) $occurrence->event->notifications_interval,
                    true,
                ))
                ->each(function (OccurrenceData $occurrence) use ($interval, $length, $from, $to): void {
                    $sendAt = $occurrence->starts->copy()->subtract($length);

                    if (! $sendAt->isBetween($from, $to)
                        || ! SendUpcomingEventNotification::canSendNotification($occurrence->event, $occurrence)
                        || ! self::claim($occurrence, $interval)) {
                        return;
                    }

                    SendUpcomingEventNotification::handle($occurrence->event, $interval, $sendAt, $occurrence);
                });
        });
    }

    /**
     * @return Builder<Event>
     */
    protected static function remindable(): Builder
    {
        return Event::query()->where('notifications_enabled', true);
    }

    /**
     * Claim the reminder, returning false when it was already queued.
     */
    protected static function claim(OccurrenceData $occurrence, NotificationInterval $interval): bool
    {
        return Cache::add(
            sprintf(
                'event-reminder:%s:%s:%s',
                tenant()?->getTenantKey() ?? 'central',
                $occurrence->key(),
                $interval->value,
            ),
            true,
            now()->addDays(2),
        );
    }
}
