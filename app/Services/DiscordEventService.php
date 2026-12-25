<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Events\OccurrenceData;
use App\Jobs\Tenant\SyncDiscordEvent;
use App\Models\DiscordEventPost;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Pipes\ConvertHtmlToMarkdown;
use App\Settings\IntegrationSettings;
use App\Support\Brand;
use App\Support\Discord\DiscordComponents;
use App\Support\Discord\DiscordEmbed;
use App\Support\TenantUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Pipeline;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use JsonException;

use function sprintf;

class DiscordEventService
{
    /**
     * How many days before it starts a date is posted.
     */
    public const int POST_DAYS_AHEAD = 7;

    /**
     * How many days after it starts a post is still kept up to date.
     */
    public const int KEEP_DAYS_AFTER = 3;

    /**
     * How many names a response lists before the rest are counted.
     */
    protected const int NAMES_SHOWN = 20;

    protected const string CANCELLED_COLOR = '#EF4444';

    public static function isEnabled(): bool
    {
        return filled(self::setting('discord_server'))
            && self::setting('discord_enabled')
            && (filled(self::setting('event_channel')) || self::setting('sync_events'));
    }

    /**
     * Queue the event's Discord posts to be brought up to date.
     */
    public static function queue(?Event $event): void
    {
        if ($event instanceof Event && self::isEnabled()) {
            dispatch(new SyncDiscordEvent((int) $event->getKey()))->delay(now()->addSeconds(5));
        }
    }

    /**
     * Update the event's Discord posts and add the ones that are due.
     *
     * @throws ConnectionException
     * @throws JsonException
     */
    public static function sync(Event $event): void
    {
        if (! self::isEnabled()) {
            return;
        }

        Cache::lock(sprintf('discord-event:%s:%s', tenant()?->getTenantKey() ?? 'central', $event->getKey()), 120)
            ->block(30, function () use ($event): void {
                self::reconcile($event);

                EventOccurrenceService::forEvent($event, now(), now()->addDays(self::POST_DAYS_AHEAD))
                    ->reject(
                        fn (OccurrenceData $occurrence): bool => $occurrence->isCancelled() || $occurrence->hasEnded(),
                    )
                    ->each(function (OccurrenceData $occurrence): void {
                        self::publish($occurrence);
                    });
            });
    }

    /**
     * Build the occurrence's message with the buttons that work right now.
     *
     * @return array<string, mixed>
     */
    public static function message(OccurrenceData $occurrence): array
    {
        $event = $occurrence->event;
        $responses = EventRegistrationService::responses($occurrence);
        $cancelled = $occurrence->isCancelled();

        $embed = DiscordEmbed::make()
            ->title($cancelled ? sprintf('Cancelled: %s', $event->name) : $event->name)
            ->url(self::url($occurrence))
            ->color($cancelled ? self::CANCELLED_COLOR : Brand::PRIMARY_HEX)
            ->description(Str::limit(self::plain($event->description), 600))
            ->thumbnail($event->image?->image_url)
            ->field('Starts', self::timestamp($occurrence))
            ->field('Location', $event->location)
            ->field('Calendar', $event->calendar?->name)
            ->field('Reason', $cancelled ? $occurrence->occurrence?->notes : null, inline: false);

        if (! $cancelled) {
            $going = EventRegistrationStatus::GOING->getMemberLabel();
            $attended = EventRegistrationStatus::ATTENDED->value;

            collect(self::responseGroups())->each(function (array $statuses, string $label) use (
                $embed,
                $responses,
                $going,
                $attended,
            ): void {
                $names = collect($statuses)
                    ->flatMap(
                        fn (EventRegistrationStatus $status): Collection => $responses->get($status->value, collect()),
                    )
                    ->map(fn (EventRegistration $registration): string => $registration->user->display_name)
                    ->sort()
                    ->values();

                if ($names->isNotEmpty() || ($label === $going && ! $responses->has($attended))) {
                    $embed->field(sprintf('%s (%d)', $label, $names->count()), self::names($names));
                }
            });
        }

        return [
            'embeds' => [$embed->toArray()],
            'components' => self::buttons($occurrence),
            'allowed_mentions' => ['parse' => []],
        ];
    }

    /**
     * Remember that the occurrence's post already shows the given message.
     *
     * @param  array<string, mixed>  $message
     *
     * @throws JsonException
     */
    public static function markShown(OccurrenceData $occurrence, array $message): void
    {
        DiscordEventPost::query()
            ->where('event_id', $occurrence->event->getKey())
            ->where('starts', $occurrence->starts)
            ->update(['message_hash' => self::hash($message)]);
    }

    /**
     * Remove a post from Discord.
     *
     * @throws ConnectionException
     */
    public static function remove(?string $channelId, ?string $messageId, ?string $scheduledEventId): void
    {
        if (filled($channelId) && filled($messageId)) {
            DiscordService::deleteMessage($channelId, $messageId);
        }

        if (filled($scheduledEventId) && filled(self::setting('discord_server'))) {
            DiscordService::deleteScheduledEvent((string) self::setting('discord_server'), $scheduledEventId);
        }
    }

    /**
     * Follow moved dates, drop removed ones, and refresh the rest.
     *
     * @throws ConnectionException
     * @throws JsonException
     */
    protected static function reconcile(Event $event): void
    {
        DiscordEventPost::query()
            ->where('event_id', $event->getKey())
            ->where('starts', '>=', now()->subDays(self::KEEP_DAYS_AFTER))
            ->get()
            ->each(function (DiscordEventPost $post) use ($event): void {
                $occurrence = $event->repeats
                    ? EventOccurrenceService::find($event, $post->starts)
                    : EventOccurrenceService::nearest($event);

                if (! $occurrence instanceof OccurrenceData) {
                    self::remove($post->channel_id, $post->message_id, $post->scheduled_event_id);
                    $post->delete();

                    return;
                }

                $post->fill(['starts' => $occurrence->starts, 'ends' => $occurrence->ends])->save();

                self::refresh($post, $occurrence);
            });
    }

    /**
     * Create whatever the occurrence is still missing in Discord.
     *
     * @throws ConnectionException
     * @throws JsonException
     */
    protected static function publish(OccurrenceData $occurrence): void
    {
        $post = DiscordEventPost::query()->firstOrCreate([
            'event_id' => $occurrence->event->getKey(),
            'starts' => $occurrence->starts,
        ], ['ends' => $occurrence->ends]);

        if (blank($post->message_id) && filled($channelId = self::setting('event_channel'))) {
            $message = self::message($occurrence);

            $post->fill([
                'message_id' => DiscordService::postMessage((string) $channelId, $message),
                'channel_id' => $channelId,
                'message_hash' => self::hash($message),
            ])->save();
        }

        if (blank($post->scheduled_event_id) && self::setting('sync_events') && $occurrence->starts->isFuture()) {
            $scheduled = self::scheduledEvent($occurrence);

            $post->fill([
                'scheduled_event_id' => DiscordService::createScheduledEvent(
                    (string) self::setting('discord_server'),
                    $scheduled,
                ),
                'scheduled_event_hash' => self::hash($scheduled),
            ])->save();
        }
    }

    /**
     * Update what Discord shows for the occurrence when it has changed.
     *
     * @throws ConnectionException
     * @throws JsonException
     */
    protected static function refresh(DiscordEventPost $post, OccurrenceData $occurrence): void
    {
        $message = self::message($occurrence);

        if (filled($post->message_id) && $post->message_hash !== self::hash($message)
            && DiscordService::updateMessage((string) $post->channel_id, $post->message_id, $message)) {
            $post->update(['message_hash' => self::hash($message)]);
        }

        if (blank($post->scheduled_event_id) || ! $occurrence->starts->isFuture()) {
            return;
        }

        $guildId = (string) self::setting('discord_server');

        if ($occurrence->isCancelled()) {
            DiscordService::deleteScheduledEvent($guildId, $post->scheduled_event_id);
            $post->update(['scheduled_event_id' => null, 'scheduled_event_hash' => null]);

            return;
        }

        $scheduled = self::scheduledEvent($occurrence);

        if ($post->scheduled_event_hash !== self::hash($scheduled)
            && DiscordService::updateScheduledEvent($guildId, $post->scheduled_event_id, $scheduled)) {
            $post->update(['scheduled_event_hash' => self::hash($scheduled)]);
        }
    }

    /**
     * The occurrence as an entry for the server's own Events list.
     *
     * @return array<string, mixed>
     */
    protected static function scheduledEvent(OccurrenceData $occurrence): array
    {
        $event = $occurrence->event;
        $ends = $occurrence->ends->greaterThan($occurrence->starts)
            ? $occurrence->ends
            : $occurrence->starts->copy()->addHour();

        return [
            'name' => Str::limit($event->name, 97),
            'description' => Str::limit(self::plain($event->description), 800)."\n\n".self::url($occurrence),
            'scheduled_start_time' => $occurrence->starts->toIso8601String(),
            'scheduled_end_time' => $ends->toIso8601String(),
            'privacy_level' => 2,
            'entity_type' => 3,
            'channel_id' => null,
            'entity_metadata' => ['location' => Str::limit($event->location ?: 'See event details', 97)],
        ];
    }

    /**
     * The RSVP and check-in buttons that work at this moment.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function buttons(OccurrenceData $occurrence): array
    {
        if ($occurrence->isCancelled()) {
            return [];
        }

        $rsvp = EventRegistrationService::canRespond($occurrence)
            ? collect(
                EventRegistrationStatus::memberResponses(),
            )->map(fn (EventRegistrationStatus $status): array => DiscordComponents::button(
                label: $status->getMemberLabel(),
                customId: sprintf('rsvp:%s:%s', $status->value, $occurrence->key()),
                style: $status === EventRegistrationStatus::GOING
? DiscordComponents::SUCCESS
: DiscordComponents::SECONDARY,
            ))
            : collect();

        $checkIn = now()->isBetween(...EventAttendanceService::windowFor($occurrence))
            ? collect(
                [
                    DiscordComponents::button(
                        'Check In',
                        sprintf('check-in:%s', $occurrence->key()),
                        DiscordComponents::PRIMARY,
                    ),
                ],
            )
            : collect();

        return DiscordComponents::rows($rsvp->merge($checkIn)->all());
    }

    /**
     * Get the statuses listed under each heading of the post.
     *
     * @return array<string, list<EventRegistrationStatus>>
     */
    protected static function responseGroups(): array
    {
        return [
            'Checked In' => [EventRegistrationStatus::ATTENDED],
            EventRegistrationStatus::GOING->getMemberLabel() => [EventRegistrationStatus::GOING],
            EventRegistrationStatus::TENTATIVE->getMemberLabel() => [
                EventRegistrationStatus::TENTATIVE,
                EventRegistrationStatus::INTERESTED,
            ],
            EventRegistrationStatus::NOT_GOING->getMemberLabel() => [
                EventRegistrationStatus::NOT_GOING,
                EventRegistrationStatus::DECLINED,
            ],
        ];
    }

    /**
     * @param  Collection<int, string>  $names
     */
    protected static function names(Collection $names): string
    {
        if ($names->isEmpty()) {
            return 'No one yet';
        }

        $more = $names->count() - self::NAMES_SHOWN;

        return $names
            ->take(self::NAMES_SHOWN)
            ->when($more > 0, fn (Collection $names): Collection => $names->push(sprintf('and %d more', $more)))
            ->implode("\n");
    }

    protected static function timestamp(OccurrenceData $occurrence): string
    {
        return sprintf('<t:%1$d:F> (<t:%1$d:R>)', $occurrence->starts->getTimestamp());
    }

    protected static function url(OccurrenceData $occurrence): string
    {
        return Uri::of(TenantUrl::to((string) $occurrence->event->relative_url))
            ->withQuery(['occurrence' => $occurrence->starts->getTimestamp()])
            ->value();
    }

    protected static function plain(?string $html): string
    {
        return filled($html)
            ? (string) Pipeline::send($html)->through([ConvertHtmlToMarkdown::class])->thenReturn()
            : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws JsonException
     */
    protected static function hash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    protected static function setting(string $key): mixed
    {
        /** @var IntegrationSettings $settings */
        $settings = resolve(IntegrationSettings::class);

        return data_get($settings->discord_settings, $key);
    }
}
