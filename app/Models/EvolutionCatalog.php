<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\EvolutionRecordType;
use App\Traits\CanBeOrdered;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use App\Traits\HasResourceLabel;
use App\Traits\HasResourceUrl;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\EloquentSortable\Sortable;

#[Fillable([
    'name',
    'description',
    'objective',
    'default_duration_minutes',
    'record_type',
    'record_text',
    'order',
    'created_at',
    'updated_at',
])]
#[Table(name: 'evolution_catalog')]
class EvolutionCatalog extends Model implements HasLabel, Sortable
{
    use CanBeOrdered;
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasFactory;
    use HasResourceLabel;
    use HasResourceUrl;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'record_type' => EvolutionRecordType::NONE->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'default_duration_minutes' => 'integer',
            'record_type' => EvolutionRecordType::class,
        ];
    }

    /**
     * Get the competencies the entry grants.
     *
     * @return BelongsToMany<Competency, $this, EvolutionCatalogCompetency>
     */
    public function competencies(): BelongsToMany
    {
        return $this->belongsToMany(Competency::class, EvolutionCatalogCompetency::class)
            ->using(EvolutionCatalogCompetency::class);
    }

    /**
     * Get the credentials the entry grants.
     *
     * @return BelongsToMany<Credential, $this, EvolutionCatalogCredential>
     */
    public function credentials(): BelongsToMany
    {
        return $this->belongsToMany(Credential::class, EvolutionCatalogCredential::class)
            ->using(EvolutionCatalogCredential::class);
    }
}
