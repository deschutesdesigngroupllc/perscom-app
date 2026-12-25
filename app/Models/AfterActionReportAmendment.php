<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\RollState;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

use function count;
use function sprintf;

#[Fillable([
    'after_action_report_id',
    'user_id',
    'changeset',
    'created_at',
])]
class AfterActionReportAmendment extends Model
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasFactory;

    public const null UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changeset' => 'array',
        ];
    }

    /**
     * Get the report that was amended.
     *
     * @return BelongsTo<AfterActionReport, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(AfterActionReport::class, 'after_action_report_id');
    }

    /**
     * Get the member who amended the report.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Determine whether the amendment changed the roll.
     */
    public function changedRoll(): bool
    {
        return filled($this->changed('roll'));
    }

    /**
     * Say what the amendment changed, one sentence per change.
     *
     * @return list<string>
     */
    public function describe(): array
    {
        $sections = collect($this->changed('sections'))
            ->map(fn (string $section): string => Str::headline($section));

        return [
            ...($sections->isEmpty() ? [] : [sprintf('Updated %s', static::sentenceList($sections->all()))]),
            ...collect($this->changed('roll'))
                ->map(fn (array $change): string => static::describeRollChange($change))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array{user_id?: int|null, name?: string|null, from?: string|null, to?: string|null}  $change
     */
    protected static function describeRollChange(array $change): string
    {
        $name = $change['name'] ?? 'a member';
        $from = RollState::tryFrom((string) ($change['from'] ?? ''))?->getLabel();
        $to = RollState::tryFrom((string) ($change['to'] ?? ''))?->getLabel();

        return match (true) {
            $to === null => sprintf('Removed %s from the roll (was %s)', $name, $from ?? 'not marked'),
            $from === null => sprintf('Added %s to the roll as %s', $name, $to),
            default => sprintf('Marked %s %s (was %s)', $name, $to, $from),
        };
    }

    /**
     * @param  array<int, string>  $items
     */
    protected static function sentenceList(array $items): string
    {
        return count($items) === 2
            ? implode(' and ', $items)
            : collect($items)->join(', ', ', and ');
    }

    /**
     * Get one part of what the amendment changed.
     *
     * @return array<int, mixed>
     */
    protected function changed(string $part): array
    {
        return Arr::wrap(data_get($this->getAttribute('changeset'), $part, []));
    }
}
