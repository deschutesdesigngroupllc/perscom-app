<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\ShouldGenerateNewsfeedItems;
use App\Observers\TrainingRecordObserver;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasAttachments;
use App\Traits\HasAuthor;
use App\Traits\HasComments;
use App\Traits\HasCustomFieldData;
use App\Traits\HasDocument;
use App\Traits\HasEvent;
use App\Traits\HasEvolution;
use App\Traits\HasLogs;
use App\Traits\HasModelNotifications;
use App\Traits\HasResourceLabel;
use App\Traits\HasResourceUrl;
use App\Traits\HasUser;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int|null $instructor_id
 * @property int|null $author_id
 * @property int|null $document_id
 * @property int|null $event_id
 * @property int|null $event_occurrence_id
 * @property string|null $text
 * @property array<array-key, mixed>|null $data
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Activity> $activities
 * @property-read int|null $activities_count
 * @property-read Collection<int, Attachment> $attachments
 * @property-read int|null $attachments_count
 * @property-read User|null $author
 * @property-read Collection<int, Comment> $comments
 * @property-read int|null $comments_count
 * @property-read TrainingRecordCredential|TrainingRecordCompetency|null $pivot
 * @property-read Collection<int, Competency> $competencies
 * @property-read int|null $competencies_count
 * @property-read Collection<int, Credential> $credentials
 * @property-read int|null $credentials_count
 * @property-read Document|null $document
 * @property-read string|null $document_parsed
 * @property-read Event|null $event
 * @property-read EventOccurrence|null $eventOccurrence
 * @property-read User|null $instructor
 * @property-read string $label
 * @property-read Collection<int, Activity> $logs
 * @property-read int|null $logs_count
 * @property-read Collection<int, ModelNotification> $modelNotifications
 * @property-read int|null $model_notifications_count
 * @property-read string|null $relative_url
 * @property-read string|null $url
 * @property-read User|null $user
 *
 * @method static Builder<static>|TrainingRecord author(\App\Models\User $user)
 * @method static Builder<static>|TrainingRecord document(\App\Models\Document $document)
 * @method static Builder<static>|TrainingRecord event(\App\Models\Event $event)
 * @method static \Database\Factories\TrainingRecordFactory factory($count = null, $state = [])
 * @method static Builder<static>|TrainingRecord newModelQuery()
 * @method static Builder<static>|TrainingRecord newQuery()
 * @method static Builder<static>|TrainingRecord query()
 * @method static Builder<static>|TrainingRecord user(\App\Models\User $user)
 * @method static Builder<static>|TrainingRecord whereAuthorId($value)
 * @method static Builder<static>|TrainingRecord whereCreatedAt($value)
 * @method static Builder<static>|TrainingRecord whereData($value)
 * @method static Builder<static>|TrainingRecord whereDocumentId($value)
 * @method static Builder<static>|TrainingRecord whereEventId($value)
 * @method static Builder<static>|TrainingRecord whereEventOccurrenceId($value)
 * @method static Builder<static>|TrainingRecord whereId($value)
 * @method static Builder<static>|TrainingRecord whereInstructorId($value)
 * @method static Builder<static>|TrainingRecord whereText($value)
 * @method static Builder<static>|TrainingRecord whereUpdatedAt($value)
 * @method static Builder<static>|TrainingRecord whereUserId($value)
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
#[ObservedBy(TrainingRecordObserver::class)]
#[Fillable([
    'id',
    'instructor_id',
    'text',
    'created_at',
    'updated_at',
])]
#[Table(name: 'records_trainings')]
class TrainingRecord extends Model implements HasLabel, ShouldGenerateNewsfeedItems
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasAttachments;
    use HasAuthor;
    use HasComments;
    use HasCustomFieldData;
    use HasDocument;
    use HasEvent;
    use HasEvolution;
    use HasFactory;
    use HasLogs;
    use HasModelNotifications;
    use HasResourceLabel;
    use HasResourceUrl;
    use HasUser;

    public function competencies(): BelongsToMany
    {
        return $this->belongsToMany(Competency::class, TrainingRecordCompetency::class)
            ->using(TrainingRecordCompetency::class);
    }

    public function credentials(): BelongsToMany
    {
        return $this->belongsToMany(Credential::class, TrainingRecordCredential::class)
            ->using(TrainingRecordCredential::class)
            ->withPivot(['id', 'issued_at', 'expires_at']);
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function headlineForNewsfeedItem(): string
    {
        return 'A training record has been added for '.$this->user->name;
    }

    public function textForNewsfeedItem(): ?string
    {
        return $this->text;
    }

    public function itemForNewsfeedItem(): ?string
    {
        return optional($this->event, fn (Event $event): string => 'Event: '.$event->name);
    }

    public function recipientForNewsfeedItem(): ?User
    {
        return $this->user;
    }
}
