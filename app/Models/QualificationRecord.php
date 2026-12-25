<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\ShouldGenerateNewsfeedItems;
use App\Models\Scopes\QualificationRecordScope;
use App\Observers\QualificationRecordObserver;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasAttachments;
use App\Traits\HasAuthor;
use App\Traits\HasComments;
use App\Traits\HasCustomFieldData;
use App\Traits\HasDocument;
use App\Traits\HasLogs;
use App\Traits\HasModelNotifications;
use App\Traits\HasResourceLabel;
use App\Traits\HasResourceUrl;
use App\Traits\HasUser;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int|null $qualification_id
 * @property int|null $document_id
 * @property int|null $author_id
 * @property string|null $text
 * @property Carbon|null $expires_at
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
 * @property-read Document|null $document
 * @property-read string|null $document_parsed
 * @property-read string $label
 * @property-read Collection<int, Activity> $logs
 * @property-read int|null $logs_count
 * @property-read Collection<int, ModelNotification> $modelNotifications
 * @property-read int|null $model_notifications_count
 * @property-read Qualification|null $qualification
 * @property-read string|null $relative_url
 * @property-read string|null $url
 * @property-read User|null $user
 *
 * @method static Builder<static>|QualificationRecord author(\App\Models\User $user)
 * @method static Builder<static>|QualificationRecord document(\App\Models\Document $document)
 * @method static Builder<static>|QualificationRecord expired()
 * @method static Builder<static>|QualificationRecord expiringWithin(int $days)
 * @method static \Database\Factories\QualificationRecordFactory factory($count = null, $state = [])
 * @method static Builder<static>|QualificationRecord newModelQuery()
 * @method static Builder<static>|QualificationRecord newQuery()
 * @method static Builder<static>|QualificationRecord query()
 * @method static Builder<static>|QualificationRecord user(\App\Models\User $user)
 * @method static Builder<static>|QualificationRecord whereAuthorId($value)
 * @method static Builder<static>|QualificationRecord whereCreatedAt($value)
 * @method static Builder<static>|QualificationRecord whereData($value)
 * @method static Builder<static>|QualificationRecord whereDocumentId($value)
 * @method static Builder<static>|QualificationRecord whereExpiresAt($value)
 * @method static Builder<static>|QualificationRecord whereId($value)
 * @method static Builder<static>|QualificationRecord whereQualificationId($value)
 * @method static Builder<static>|QualificationRecord whereText($value)
 * @method static Builder<static>|QualificationRecord whereUpdatedAt($value)
 * @method static Builder<static>|QualificationRecord whereUserId($value)
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
#[ObservedBy(QualificationRecordObserver::class)]
#[ScopedBy(QualificationRecordScope::class)]
#[Fillable([
    'id',
    'qualification_id',
    'text',
    'expires_at',
    'created_at',
    'updated_at',
])]
#[Table(name: 'records_qualifications')]
class QualificationRecord extends Model implements HasLabel, ShouldGenerateNewsfeedItems
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasAttachments;
    use HasAuthor;
    use HasComments;
    use HasCustomFieldData;
    use HasDocument;
    use HasFactory;
    use HasLogs;
    use HasModelNotifications;
    use HasResourceLabel;
    use HasResourceUrl;
    use HasUser;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function qualification(): BelongsTo
    {
        return $this->belongsTo(Qualification::class);
    }

    public function headlineForNewsfeedItem(): string
    {
        return 'A qualification record has been added for '.$this->user->name;
    }

    public function textForNewsfeedItem(): ?string
    {
        return $this->text;
    }

    public function itemForNewsfeedItem(): ?string
    {
        return 'Qualification: '.$this->qualification->name;
    }

    public function recipientForNewsfeedItem(): ?User
    {
        return $this->user;
    }

    #[Scope]
    protected function expiringWithin(Builder $query, int $days): Builder
    {
        return $query->whereBetween('expires_at', [now(), now()->addDays($days)]);
    }

    #[Scope]
    protected function current(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $query): Builder => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()),
        );
    }

    #[Scope]
    protected function expired(Builder $query): Builder
    {
        return $query->where('expires_at', '<=', now());
    }
}
