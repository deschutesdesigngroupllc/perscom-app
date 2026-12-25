<?php

declare(strict_types=1);

namespace App\Models\Enums;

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
}
