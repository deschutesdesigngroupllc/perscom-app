<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\EvolutionCatalogs;

use App\Filament\App\Resources\BaseResource;
use App\Filament\App\Resources\EvolutionCatalogs\Pages\CreateEvolutionCatalog;
use App\Filament\App\Resources\EvolutionCatalogs\Pages\EditEvolutionCatalog;
use App\Filament\App\Resources\EvolutionCatalogs\Pages\ListEvolutionCatalogs;
use App\Filament\App\Resources\EvolutionCatalogs\Schemas\EvolutionCatalogForm;
use App\Filament\App\Resources\EvolutionCatalogs\Tables\EvolutionCatalogsTable;
use App\Models\EvolutionCatalog;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

class EvolutionCatalogResource extends BaseResource
{
    protected static ?string $model = EvolutionCatalog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Evolution Catalog';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'evolution-catalog';

    protected static ?string $modelLabel = 'catalog entry';

    protected static ?string $pluralModelLabel = 'evolution catalog';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return EvolutionCatalogForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EvolutionCatalogsTable::configure($table);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListEvolutionCatalogs::route('/'),
            'create' => CreateEvolutionCatalog::route('/create'),
            'edit' => EditEvolutionCatalog::route('/{record}/edit'),
        ];
    }

    /**
     * @param  EvolutionCatalog  $record
     * @return string[]
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (blank($record->objective)) {
            return [];
        }

        return [
            Str::of($record->objective)->stripTags()->limit()->squish()->toString(),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'description', 'objective', 'record_text'];
    }
}
