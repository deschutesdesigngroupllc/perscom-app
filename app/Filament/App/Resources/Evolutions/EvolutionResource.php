<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions;

use App\Filament\App\Resources\BaseResource;
use App\Filament\App\Resources\Evolutions\Pages\CreateEvolution;
use App\Filament\App\Resources\Evolutions\Pages\EditEvolution;
use App\Filament\App\Resources\Evolutions\Pages\ListEvolutions;
use App\Filament\App\Resources\Evolutions\Pages\ViewEvolution;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionForm;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionInfolist;
use App\Filament\App\Resources\Evolutions\Tables\EvolutionsTable;
use App\Models\Evolution;
use App\Models\User;
use App\Services\EvolutionService;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use UnitEnum;

class EvolutionResource extends BaseResource
{
    protected static ?string $model = Evolution::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return EvolutionForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return EvolutionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EvolutionsTable::configure($table);
    }

    /**
     * Get the evolutions the member may view.
     *
     * @return Builder<Evolution>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Evolution> $query */
        $query = parent::getEloquentQuery()->with(['event', 'occurrence', 'units']);

        $user = Auth::user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->can('viewEvery', Evolution::class)) {
            return $query;
        }

        return $query->naming(EvolutionService::involvedUnitIds($user));
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListEvolutions::route('/'),
            'create' => CreateEvolution::route('/create'),
            'view' => ViewEvolution::route('/{record}'),
            'edit' => EditEvolution::route('/{record}/edit'),
        ];
    }

    /**
     * @param  Evolution  $record
     */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record?->event?->name;
    }

    /**
     * @param  Evolution  $record
     */
    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return $record->event->name ?? $record->getLabel();
    }

    /**
     * @param  Evolution  $record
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
        return ['event.name', 'event.location', 'objective', 'record_text', 'units.name', 'catalogEntry.name'];
    }
}
