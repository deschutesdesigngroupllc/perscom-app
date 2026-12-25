<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasAuthor;
use App\Traits\HasResourceLabel;
use App\Traits\HasResourceUrl;
use Carbon\CarbonInterface;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

use function sprintf;

#[Fillable([
    'event_id',
    'event_occurrence_id',
    'evolution_catalog_id',
    'objective',
    'report_mode',
    'record_type',
    'record_text',
    'created_at',
    'updated_at',
])]
class Evolution extends Model implements HasLabel
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasAuthor;
    use HasFactory;
    use HasResourceLabel;
    use HasResourceUrl;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'report_mode' => EvolutionReportMode::PER_UNIT->value,
        'record_type' => EvolutionRecordType::NONE->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'report_mode' => EvolutionReportMode::class,
            'record_type' => EvolutionRecordType::class,
        ];
    }

    /**
     * Determine whether the evolution takes an After-Action Report.
     */
    public function requiresReport(): bool
    {
        return $this->report_mode !== EvolutionReportMode::NONE;
    }

    /**
     * Determine whether the date the evolution was made for is cancelled.
     */
    public function isCancelled(): bool
    {
        return filled($this->event_occurrence_id) && (bool) $this->occurrence?->is_cancelled;
    }

    /**
     * Get when the evolution starts: its own date, or the event's.
     */
    public function startsAt(): ?CarbonInterface
    {
        return $this->occurrence->starts ?? $this->event?->starts;
    }

    /**
     * Get when the evolution ends: its own date, or the event's.
     */
    public function endsAt(): ?CarbonInterface
    {
        return $this->occurrence instanceof EventOccurrence
            ? $this->occurrence->ends
            : $this->event?->ends;
    }

    /**
     * Get the event the evolution decorates.
     *
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Get the occurrence of a repeating event the evolution decorates.
     *
     * @return BelongsTo<EventOccurrence, $this>
     */
    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(EventOccurrence::class, 'event_occurrence_id');
    }

    /**
     * Get the catalog entry the evolution was scheduled from.
     *
     * @return BelongsTo<EvolutionCatalog, $this>
     */
    public function catalogEntry(): BelongsTo
    {
        return $this->belongsTo(EvolutionCatalog::class, 'evolution_catalog_id');
    }

    /**
     * Get the units named on the evolution, without their sub-units.
     *
     * @return BelongsToMany<Unit, $this, EvolutionUnit>
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, EvolutionUnit::class)
            ->using(EvolutionUnit::class);
    }

    /**
     * Order the query by when each evolution starts.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function orderByStart(Builder $query, string $direction = 'asc'): void
    {
        $query->orderByRaw(sprintf(
            'COALESCE((%s), (%s)) %s',
            'select starts from events_occurrences where events_occurrences.id = evolutions.event_occurrence_id',
            'select starts from events where events.id = evolutions.event_id',
            Str::lower($direction) === 'desc' ? 'desc' : 'asc',
        ));
    }

    /**
     * Limit the query to evolutions that name any of the units.
     *
     * @param  Builder<$this>  $query
     * @param  array<int, int>  $unitIds
     */
    #[Scope]
    protected function naming(Builder $query, array $unitIds): void
    {
        $query->whereHas('units', fn (Builder $query): Builder => $query->whereIn('units.id', $unitIds));
    }
}
