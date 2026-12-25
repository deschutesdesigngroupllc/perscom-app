<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\EvolutionCatalogs\Pages;

use App\Filament\App\Resources\EvolutionCatalogs\EvolutionCatalogResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEvolutionCatalogs extends ListRecords
{
    protected static string $resource = EvolutionCatalogResource::class;

    protected ?string $subheading = 'Pre-defined evolutions leaders pick from when scheduling.';

    /**
     * @return CreateAction[]
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
