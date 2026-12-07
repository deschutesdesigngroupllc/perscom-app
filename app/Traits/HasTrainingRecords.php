<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Credential;
use App\Models\TrainingRecord;
use Eloquent;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

/**
 * @mixin Eloquent
 */
trait HasTrainingRecords
{
    use HasRelationships;

    public function training_records(): HasMany
    {
        return $this->hasMany(TrainingRecord::class);
    }

    public function credentials(): HasManyDeep
    {
        return $this->hasManyDeep(
            Credential::class,
            [TrainingRecord::class, 'records_trainings_credentials'],
        );
    }

    #[Scope]
    protected function whereHasExpiringCredentials(Builder $query, int $days = 30): Builder
    {
        return $query->whereHas('training_records.credentials', fn (Builder $query): Builder => $query
            ->whereBetween('records_trainings_credentials.expires_at', [now(), now()->addDays($days)]));
    }

    #[Scope]
    protected function whereHasExpiredCredentials(Builder $query): Builder
    {
        return $query->whereHas('training_records.credentials', fn (Builder $query): Builder => $query
            ->where('records_trainings_credentials.expires_at', '<=', now()));
    }
}
