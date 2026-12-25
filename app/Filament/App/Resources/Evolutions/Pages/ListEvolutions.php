<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Pages;

use App\Filament\App\Resources\Evolutions\EvolutionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEvolutions extends ListRecords
{
    protected static string $resource = EvolutionResource::class;

    protected ?string $subheading = 'Dated activities scheduled for units, each with its own event and RSVPs.';

    /**
     * @return CreateAction[]
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Schedule evolution'),
        ];
    }
}
