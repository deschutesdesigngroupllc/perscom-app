<?php

declare(strict_types=1);

namespace App\Models\Enums;

use App\Models\CombatRecord;
use App\Models\ServiceRecord;
use App\Models\TrainingRecord;
use Filament\Support\Contracts\HasLabel;

enum EvolutionRecordType: string implements HasLabel
{
    case TRAINING = 'training';
    case COMBAT = 'combat';
    case SERVICE = 'service';
    case NONE = 'none';

    public function getLabel(): string
    {
        return match ($this) {
            EvolutionRecordType::TRAINING => 'Training',
            EvolutionRecordType::COMBAT => 'Combat',
            EvolutionRecordType::SERVICE => 'Service',
            EvolutionRecordType::NONE => 'None',
        };
    }

    /**
     * Get the record model the type produces, if it produces one.
     *
     * @return class-string<TrainingRecord|CombatRecord|ServiceRecord>|null
     */
    public function model(): ?string
    {
        return match ($this) {
            EvolutionRecordType::TRAINING => TrainingRecord::class,
            EvolutionRecordType::COMBAT => CombatRecord::class,
            EvolutionRecordType::SERVICE => ServiceRecord::class,
            EvolutionRecordType::NONE => null,
        };
    }
}
