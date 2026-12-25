<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\NotificationChannel;
use App\Observers\EventObserver;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasAttachments;
use App\Traits\HasAuthor;
use App\Traits\HasCategories;
use App\Traits\HasComments;
use App\Traits\HasImages;
use App\Traits\HasResourceLabel;
use App\Traits\HasResourceUrl;
use App\Traits\HasSchedule;
use App\Traits\HasTags;
use Carbon\CarbonInterval;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

use function call_user_func;

/**
 * @property int $id
 * @property string $name
 * @property int|null $calendar_id
 * @property string|null $description
 * @property string|null $content
 * @property string|null $location
 * @property string|null $url
 * @property int|null $author_id
 * @property bool $all_day
 * @property Carbon $starts
 * @property Carbon|null $ends
 * @property bool $repeats
 * @property bool $registration_enabled
 * @property Carbon|null $registration_deadline
 * @property bool $creates_training_record
 * @property bool $notifications_enabled
 * @property array<array-key, mixed>|null $notifications_interval
 * @property \Illuminate\Support\Collection<int, NotificationChannel>|null $notifications_channels
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Attachment> $attachments
 * @property-read int|null $attachments_count
 * @property-read User|null $author
 * @property-read Calendar|null $calendar
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Category> $categories
 * @property-read int|null $categories_count
 * @property-read EventCategory|null $categoryPivot
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Comment> $comments
 * @property-read int|null $comments_count
 * @property-read bool $has_passed
 * @property-read Image|null $image
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Image> $images
 * @property-read int|null $images_count
 * @property-read string $label
 * @property-read CarbonInterval|null $length
 * @property-read \Illuminate\Database\Eloquent\Collection<int, EventRegistration> $eventRegistrations
 * @property-read int|null $event_registrations_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, EventRegistration> $occurrenceRegistrations
 * @property-read int|null $occurrence_registrations_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, EventOccurrence> $occurrences
 * @property-read int|null $occurrences_count
 * @property-read EventRegistration|null $registration
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $registrations
 * @property-read int|null $registrations_count
 * @property-read string|null $relative_url
 * @property-read string|null $resource_url
 * @property-read Schedule|null $schedule
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Tag> $tags
 * @property-read int|null $tags_count
 *
 * @method static Builder<static>|Event author(\App\Models\User $user)
 * @method static \Database\Factories\EventFactory factory($count = null, $state = [])
 * @method static Builder<static>|Event newModelQuery()
 * @method static Builder<static>|Event newQuery()
 * @method static Builder<static>|Event query()
 * @method static Builder<static>|Event whereAllDay($value)
 * @method static Builder<static>|Event whereAuthorId($value)
 * @method static Builder<static>|Event whereCalendarId($value)
 * @method static Builder<static>|Event whereContent($value)
 * @method static Builder<static>|Event whereCreatedAt($value)
 * @method static Builder<static>|Event whereCreatesTrainingRecord($value)
 * @method static Builder<static>|Event whereDescription($value)
 * @method static Builder<static>|Event whereEnds($value)
 * @method static Builder<static>|Event whereId($value)
 * @method static Builder<static>|Event whereLocation($value)
 * @method static Builder<static>|Event whereName($value)
 * @method static Builder<static>|Event whereNotificationsChannels($value)
 * @method static Builder<static>|Event whereNotificationsEnabled($value)
 * @method static Builder<static>|Event whereNotificationsInterval($value)
 * @method static Builder<static>|Event whereRegistrationDeadline($value)
 * @method static Builder<static>|Event whereRegistrationEnabled($value)
 * @method static Builder<static>|Event whereRepeats($value)
 * @method static Builder<static>|Event whereStarts($value)
 * @method static Builder<static>|Event whereUpdatedAt($value)
 * @method static Builder<static>|Event whereUrl($value)
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
#[ObservedBy(EventObserver::class)]
#[Fillable([
    'name',
    'calendar_id',
    'description',
    'content',
    'location',
    'url',
    'all_day',
    'starts',
    'ends',
    'repeats',
    'registration_enabled',
    'registration_deadline',
    'creates_training_record',
    'notifications_enabled',
    'notifications_interval',
    'notifications_channels',
    'created_at',
    'updated_at',
])]
class Event extends Model implements HasLabel
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasAttachments;
    use HasAuthor;
    use HasCategories;
    use HasComments;
    use HasFactory;
    use HasImages;
    use HasResourceLabel;
    use HasResourceUrl {
        url as resourceUrl;
    }
    use HasSchedule;
    use HasTags;

    protected $attributes = [
        'all_day' => false,
        'repeats' => false,
        'registration_enabled' => true,
        'creates_training_record' => false,
        'notifications_enabled' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        $casts = [
            'all_day' => 'boolean',
            'starts' => 'datetime',
            'ends' => 'datetime',
            'repeats' => 'boolean',
            'registration_enabled' => 'boolean',
            'registration_deadline' => 'datetime',
            'creates_training_record' => 'boolean',
            'notifications_enabled' => 'boolean',
            'notifications_interval' => 'array',
            'notifications_channels' => AsEnumCollection::of(NotificationChannel::class),
        ];

        if ($this->all_day) {
            $casts['starts'] = 'date';
            $casts['ends'] = 'date';
        }

        return $casts;
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Series-wide registrations. Registrations for a single occurrence of a repeating event are
     * excluded so each member appears once; use occurrenceRegistrations() to reach those.
     */
    public function registrations(): BelongsToMany
    {
        return $this->belongsToMany(User::class, EventRegistration::class)
            ->withPivot(['id', 'user_id', 'event_id', 'event_occurrence_id', 'status', 'checked_in_at'])
            ->wherePivotNull('event_occurrence_id')
            ->as('registration')
            ->using(EventRegistration::class)
            ->withTimestamps();
    }

    /**
     * Registrations scoped to a single occurrence of a repeating event.
     */
    public function occurrenceRegistrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class)->whereNotNull('event_occurrence_id');
    }

    public function eventRegistrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    public function event_registrations(): HasMany
    {
        return $this->eventRegistrations();
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(EventOccurrence::class);
    }

    /**
     * Get the evolution that decorates the whole of a one-time event.
     *
     * @return HasOne<Evolution, $this>
     */
    public function evolution(): HasOne
    {
        return $this->hasOne(Evolution::class)->whereNull('event_occurrence_id');
    }

    /**
     * Get every evolution that decorates the event or one of its dates.
     *
     * @return HasMany<Evolution, $this>
     */
    public function evolutions(): HasMany
    {
        return $this->hasMany(Evolution::class);
    }

    /**
     * Get the plan that makes an evolution for each date of the event.
     *
     * @return HasOne<EvolutionSeries, $this>
     */
    public function evolutionSeries(): HasOne
    {
        return $this->hasOne(EvolutionSeries::class);
    }

    protected function hasPassed(): Attribute
    {
        return Attribute::make(
            get: function (): bool {
                if (filled($this->schedule)) {
                    return $this->schedule->has_passed;
                }

                // We need to add one minute, so we can actually do minute-by-minute
                // comparisons to now() without missing it.
                return $this->ends->addMinute()->isPast();
            }
        )->shouldCache();
    }

    protected function length(): Attribute
    {
        return Attribute::get(
            fn (): ?CarbonInterval => optional(
                $this->ends,
                fn (): CarbonInterval => $this->starts->diff($this->ends),
            ) ?? null
        )->shouldCache();
    }

    protected function url(): Attribute
    {
        return Attribute::get(function ($value): ?string {
            if (filled($value)) {
                return $value;
            }

            return call_user_func($this->resourceUrl()->get, $value, $this->attributes);
        })->shouldCache();
    }
}
