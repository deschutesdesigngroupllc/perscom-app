<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Events\OccurrenceData;
use App\Filament\App\Resources\EventResource;
use App\Jobs\Tenant\SyncDiscordEvent;
use App\Models\DiscordEventPost;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Settings\IntegrationSettings;
use App\Support\Brand;
use App\Support\Discord\DiscordComponents;
use App\Support\Discord\DiscordEmbed;
use App\Support\TenantKey;
use App\Support\TenantUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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
     * Get the posts recent enough to still be kept up to date.
     *
     * @return Builder<DiscordEventPost>
     */
    public static function kept(): Builder
    {
        return DiscordEventPost::query()->where('starts', '>=', now()->subDays(self::KEEP_DAYS_AFTER));
    }

    /**
     * Update the event's Discord posts and add the ones that are due.
     *
     * @throws ConnectionException when Discord cannot be reached
     * @throws JsonException when a message cannot be encoded
     * @throws LockTimeoutException when another sync of the event runs too long
     */
    public static function sync(Event $event): void
    {
        if (! self::isEnabled()) {
            return;
        }

        Cache::lock(TenantKey::make('discord-event', $event->getKey()), 120)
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
            ->description(Str::limit(DiscordEmbed::markdown($event->description), 600))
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
            ->forEvent($occurrence->event)
            ->where('starts', $occurrence->starts)
            ->update(['message_hash' => self::messageHash($occurrence, $message)]);
    }

    /**
     * Take the posts out of the server being left and forget them all.
     *
     * Dates that ended a while ago keep their message; nothing updates it again.
     */
    public static function forgetServer(int|string|null $guildId): void
    {
        if (filled($guildId)) {
            self::kept()->get()->each(function (DiscordEventPost $post) use ($guildId): void {
                rescue(function () use ($post, $guildId): void {
                    self::remove(
                        $post->channel_id,
                        $post->message_id,
                        $post->scheduled_event_id,
                        (string) $guildId,
                    );
                }, report: false);
            });
        }

        DiscordEventPost::query()->delete();
    }

    /**
     * Remove a post from Discord.
     *
     * @throws ConnectionException when Discord cannot be reached
     */
    public static function remove(
        ?string $channelId,
        ?string $messageId,
        ?string $scheduledEventId,
        ?string $guildId = null,
    ): void {
        $guildId ??= self::setting('discord_server');

        if (filled($channelId) && filled($messageId)) {
            DiscordService::deleteMessage($channelId, $messageId);
        }

        if (filled($scheduledEventId) && filled($guildId)) {
            DiscordService::deleteScheduledEvent((string) $guildId, $scheduledEventId);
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
        self::kept()
            ->forEvent($event)
            ->get()
            ->each(function (DiscordEventPost $post) use ($event): void {
                $occurrence = $event->repeats
                    ? EventOccurrenceService::find($event, $post->starts)
                    : EventOccurrenceService::nearest($event);

                if (! $occurrence instanceof OccurrenceData || self::isRepeated($post, $occurrence)) {
                    self::remove($post->channel_id, $post->message_id, $post->scheduled_event_id);
                    $post->delete();

                    return;
                }

                $post->fill(['starts' => $occurrence->starts, 'ends' => $occurrence->ends])->save();

                self::followChannel($post, $occurrence);
                self::refresh($post, $occurrence);
            });
    }

    /**
     * Determine whether another post already stands for the occurrence.
     */
    protected static function isRepeated(DiscordEventPost $post, OccurrenceData $occurrence): bool
    {
        return ! $post->starts->equalTo($occurrence->starts)
            && DiscordEventPost::query()
                ->forEvent($occurrence->event)
                ->where('starts', $occurrence->starts)
                ->exists();
    }

    /**
     * Move the post's message to the events channel when that has changed.
     *
     * A date that has ended is taken down without being posted again.
     *
     * @throws ConnectionException when Discord cannot be reached
     * @throws JsonException when a message cannot be encoded
     */
    protected static function followChannel(DiscordEventPost $post, OccurrenceData $occurrence): void
    {
        if (blank($post->message_id) || $post->channel_id === (string) self::setting('event_channel')) {
            return;
        }

        DiscordService::deleteMessage((string) $post->channel_id, $post->message_id);
        $post->update(['message_id' => null, 'channel_id' => null, 'message_hash' => null]);

        if (! $occurrence->hasEnded()) {
            self::postMessage($post, $occurrence);
        }
    }

    /**
     * Post the occurrence's message when it has none in the events channel.
     *
     * @throws ConnectionException when Discord cannot be reached
     * @throws JsonException when a message cannot be encoded
     */
    protected static function postMessage(DiscordEventPost $post, OccurrenceData $occurrence): void
    {
        $channelId = (string) self::setting('event_channel');

        if (filled($post->message_id) || blank($channelId)) {
            return;
        }

        $message = self::message($occurrence);

        $post->fill([
            'message_id' => DiscordService::postMessage($channelId, $message),
            'channel_id' => $channelId,
            'message_hash' => self::messageHash($occurrence, $message),
        ])->save();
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

        self::postMessage($post, $occurrence);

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
        $messageHash = self::messageHash($occurrence, $message);

        if (filled($post->message_id) && $post->message_hash !== $messageHash
            && DiscordService::updateMessage((string) $post->channel_id, $post->message_id, $message)) {
            $post->update(['message_hash' => $messageHash]);
        }

        $isListed = (bool) self::setting('sync_events');

        if (blank($post->scheduled_event_id) || ($isListed && ! $occurrence->starts->isFuture())) {
            return;
        }

        $guildId = (string) self::setting('discord_server');

        if (! $isListed || $occurrence->isCancelled()) {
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
     * Build the occurrence's entry for the server's own Events list.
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
            'description' => Str::limit(DiscordEmbed::markdown($event->description), 800)."\n\n".self::url($occurrence),
            'scheduled_start_time' => $occurrence->starts->toIso8601String(),
            'scheduled_end_time' => $ends->toIso8601String(),
            'privacy_level' => 2,
            'entity_type' => 3,
            'channel_id' => null,
            'entity_metadata' => ['location' => Str::limit($event->location ?: 'See event details', 97)],
        ];
    }

    /**
     * Get the RSVP and check-in buttons that work at this moment.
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
     * List the first names and count the rest.
     *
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
        $path = EventResource::getUrl('view', ['record' => $occurrence->event], isAbsolute: false, panel: 'app');

        return Uri::of(TenantUrl::to($path))
            ->withQuery(['occurrence' => $occurrence->starts->getTimestamp()])
            ->value();
    }

    /**
     * Hash the occurrence's message to tell later whether it has changed.
     *
     * The image counts by its path, because its link can be signed anew each time.
     *
     * @param  array<string, mixed>  $message
     *
     * @throws JsonException when the message cannot be encoded
     */
    protected static function messageHash(OccurrenceData $occurrence, array $message): string
    {
        return self::hash(data_set($message, 'embeds.0.thumbnail', $occurrence->event->image?->path));
    }

    /**
     * Hash a payload sent to Discord.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws JsonException when the payload cannot be encoded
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
