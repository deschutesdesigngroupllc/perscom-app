<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\EvolutionCatalogs\Pages;

use App\Filament\App\Resources\EvolutionCatalogs\EvolutionCatalogResource;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;

class CreateEvolutionCatalog extends CreateRecord
{
    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected static string $resource = EvolutionCatalogResource::class;
}
