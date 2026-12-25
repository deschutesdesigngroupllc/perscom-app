<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasAuthor;
use App\Traits\HasResourceLabel;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'event_id',
    'evolution_catalog_id',
    'objective',
    'report_mode',
    'record_type',
    'record_text',
    'lookahead_days',
    'created_at',
    'updated_at',
])]
#[Table(name: 'evolution_series')]
class EvolutionSeries extends Model implements HasLabel
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasAuthor;
    use HasFactory;
    use HasResourceLabel;

    /**
     * How many days ahead evolutions are made for a repeating event.
     */
    public const int DEFAULT_LOOKAHEAD_DAYS = 30;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'report_mode' => EvolutionReportMode::PER_UNIT->value,
        'record_type' => EvolutionRecordType::NONE->value,
        'lookahead_days' => self::DEFAULT_LOOKAHEAD_DAYS,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'report_mode' => EvolutionReportMode::class,
            'record_type' => EvolutionRecordType::class,
            'lookahead_days' => 'integer',
        ];
    }

    /**
     * Get the repeating event the plan makes evolutions for.
     *
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Get the catalog entry each evolution is made from.
     *
     * @return BelongsTo<EvolutionCatalog, $this>
     */
    public function catalogEntry(): BelongsTo
    {
        return $this->belongsTo(EvolutionCatalog::class, 'evolution_catalog_id');
    }

    /**
     * Get the units named on the plan, without their sub-units.
     *
     * @return BelongsToMany<Unit, $this, EvolutionSeriesUnit>
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, EvolutionSeriesUnit::class, 'evolution_series_id')
            ->using(EvolutionSeriesUnit::class);
    }
}
