<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DiscordEventPostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 * @property-read Event|null $event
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
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
