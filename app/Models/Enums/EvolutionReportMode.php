<?php

declare(strict_types=1);

namespace App\Models\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

enum EvolutionReportMode: string implements HasDescription, HasLabel
{
    case PER_UNIT = 'per_unit';
    case WHOLE_EVOLUTION = 'whole_evolution';
    case NONE = 'none';

    public function getLabel(): string
    {
        return match ($this) {
            EvolutionReportMode::PER_UNIT => 'One per Unit',
            EvolutionReportMode::WHOLE_EVOLUTION => 'One for the Evolution',
            EvolutionReportMode::NONE => 'No Report',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            EvolutionReportMode::PER_UNIT => 'Each participating unit files its own After-Action Report.',
            EvolutionReportMode::WHOLE_EVOLUTION => 'One After-Action Report is filed for the whole evolution.',
            EvolutionReportMode::NONE => 'No After-Action Report is filed for this evolution.',
        };
    }
}
