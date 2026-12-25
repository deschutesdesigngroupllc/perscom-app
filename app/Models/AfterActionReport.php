<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\AfterActionReportStatus;
use App\Observers\AfterActionReportObserver;
use App\Services\ChainOfCommandService;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasAuthor;
use App\Traits\HasResourceLabel;
use App\Traits\HasResourceUrl;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use function in_array;

#[ObservedBy(AfterActionReportObserver::class)]
#[Fillable([
    'evolution_id',
    'unit_id',
    'objective',
    'summary',
    'sustain',
    'improve',
    'status',
    'review_comment',
    'submitted_by_id',
    'submitted_at',
    'reviewed_by_id',
    'reviewed_at',
    'returned_by_id',
    'returned_at',
    'created_at',
    'updated_at',
])]
class AfterActionReport extends Model implements HasLabel
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasAuthor;
    use HasFactory;
    use HasResourceLabel;
    use HasResourceUrl;

    /**
     * The sections a report is written in.
     *
     * @var list<string>
     */
    public const array SECTIONS = ['objective', 'summary', 'sustain', 'improve'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => AfterActionReportStatus::DRAFT->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AfterActionReportStatus::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    /**
     * Determine whether the report is still being written.
     */
    public function isDraft(): bool
    {
        return $this->status === AfterActionReportStatus::DRAFT;
    }

    /**
     * Determine whether the report can be returned for correction.
     */
    public function canBeReturned(): bool
    {
        return in_array(
            $this->status,
            [AfterActionReportStatus::SUBMITTED, AfterActionReportStatus::REVIEWED],
            true,
        );
    }

    /**
     * Get the evolution the report is about.
     *
     * @return BelongsTo<Evolution, $this>
     */
    public function evolution(): BelongsTo
    {
        return $this->belongsTo(Evolution::class);
    }

    /**
     * Get the unit the report is filed for, if not the whole evolution.
     *
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Get the member who submitted the report.
     *
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_id');
    }

    /**
     * Get the leader who marked the report Reviewed.
     *
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    /**
     * Get the leader who returned the report for correction.
     *
     * @return BelongsTo<User, $this>
     */
    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by_id');
    }

    /**
     * Get the account of each member on the report's roll.
     *
     * @return HasMany<AfterActionReportRoll, $this>
     */
    public function roll(): HasMany
    {
        return $this->hasMany(AfterActionReportRoll::class);
    }

    /**
     * Get the changes made to the report after it was submitted, newest first.
     *
     * @return HasMany<AfterActionReportAmendment, $this>
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(AfterActionReportAmendment::class)->latest('created_at')->latest('id');
    }

    /**
     * Limit the query to the reports the member may read without a permission.
     *
     * A draft is read by its author and the chain of its unit; once submitted, by its roll too.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function readableBy(Builder $query, User $user): void
    {
        $ledUnitIds = ChainOfCommandService::unitIdsFor($user);

        $query->where(fn (Builder $query): Builder => $query
            ->where('after_action_reports.author_id', $user->getKey())
            ->orWhereIn('after_action_reports.unit_id', $ledUnitIds)
            ->orWhere(fn (Builder $query): Builder => $query
                ->whereNull('after_action_reports.unit_id')
                ->whereHas('evolution', fn (Builder $query): Builder => $query->naming($ledUnitIds)))
            ->orWhere(fn (Builder $query): Builder => $query
                ->where('after_action_reports.status', '!=', AfterActionReportStatus::DRAFT)
                ->whereHas('roll', fn (Builder $query): Builder => $query->where('user_id', $user->getKey()))));
    }
}
