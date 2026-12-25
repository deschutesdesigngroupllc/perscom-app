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
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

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
