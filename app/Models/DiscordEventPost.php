<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DiscordEventPostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_id
 * @property Carbon $starts
 * @property Carbon|null $ends
 * @property string|null $channel_id
 * @property string|null $message_id
 * @property string|null $message_hash
 * @property string|null $scheduled_event_id
 * @property string|null $scheduled_event_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 *
 * @method static \Database\Factories\DiscordEventPostFactory factory($count = null, $state = [])
 * @method static Builder<static>|DiscordEventPost forEvent(\App\Models\Event $event)
 * @method static Builder<static>|DiscordEventPost newModelQuery()
 * @method static Builder<static>|DiscordEventPost newQuery()
 * @method static Builder<static>|DiscordEventPost query()
 * @method static Builder<static>|DiscordEventPost whereChannelId($value)
 * @method static Builder<static>|DiscordEventPost whereCreatedAt($value)
 * @method static Builder<static>|DiscordEventPost whereEnds($value)
 * @method static Builder<static>|DiscordEventPost whereEventId($value)
 * @method static Builder<static>|DiscordEventPost whereId($value)
 * @method static Builder<static>|DiscordEventPost whereMessageHash($value)
 * @method static Builder<static>|DiscordEventPost whereMessageId($value)
 * @method static Builder<static>|DiscordEventPost whereScheduledEventHash($value)
 * @method static Builder<static>|DiscordEventPost whereScheduledEventId($value)
 * @method static Builder<static>|DiscordEventPost whereStarts($value)
 * @method static Builder<static>|DiscordEventPost whereUpdatedAt($value)
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
#[Fillable([
    'event_id',
    'starts',
    'ends',
    'channel_id',
    'message_id',
    'message_hash',
    'scheduled_event_id',
    'scheduled_event_hash',
])]
class DiscordEventPost extends Model
{
    /** @use HasFactory<DiscordEventPostFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts' => 'datetime',
            'ends' => 'datetime',
        ];
    }

    /**
     * Get the event the post is about.
     *
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    #[Scope]
    protected function forEvent(Builder $query, Event $event): Builder
    {
        return $query->where('event_id', $event->getKey());
    }
}
