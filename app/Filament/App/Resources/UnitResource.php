<?php

declare(strict_types=1);

namespace App\Filament\App\Resources;

use App\Filament\App\Resources\UnitResource\Pages\CreateUnit;
use App\Filament\App\Resources\UnitResource\Pages\EditUnit;
use App\Filament\App\Resources\UnitResource\Pages\ListUnits;
use App\Filament\App\Resources\UnitResource\RelationManagers\SlotsRelationManager;
use App\Filament\Exports\UnitExporter;
use App\Models\Scopes\HiddenScope;
use App\Models\Scopes\VisibleScope;
use App\Models\Unit;
use App\Rules\UnitParentRule;
use App\Services\ChainOfCommandService;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportBulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Guava\IconPicker\Forms\Components\IconPicker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

class UnitResource extends BaseResource
{
    protected static ?string $model = Unit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static string|UnitEnum|null $navigationGroup = 'Structure';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Unit')
                            ->icon(Heroicon::OutlinedHome)
                            ->schema([
                                TextInput::make('name')
                                    ->helperText('The name of the unit.')
                                    ->required()
                                    ->maxLength(255),
                                Select::make('parent_id')
                                    ->label('Parent Unit')
                                    ->helperText('Nest this unit beneath another unit on the roster, such as a platoon within a company.')
                                    ->relationship(
                                        name: 'parent',
                                        titleAttribute: 'name',
                                        modifyQueryUsing: fn (Builder $query, ?Unit $record): Builder => $query->when(
                                            $record instanceof Unit && $record->exists,
                                            fn (Builder $query): Builder => $query->whereKeyNot([$record->getKey(), ...$record->descendantIds()]),
                                        ),
                                    )
                                    ->rule(fn (?Unit $record): UnitParentRule => new UnitParentRule($record))
                                    ->searchable()
                                    ->preload()
                                    ->nullable(),
                                RichEditor::make('description')
                                    ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                                    ->helperText('A brief description of the unit.')
                                    ->nullable()
                                    ->maxLength(65535)
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Image')
                            ->visibleOn('edit')
                            ->icon(Heroicon::OutlinedPhoto)
                            ->schema([
                                Section::make()
                                    ->contained(false)
                                    ->hiddenLabel()
                                    ->relationship('image', fn ($state): bool => filled(data_get($state, 'path')))
                                    ->schema([
                                        FileUpload::make('path')
                                            ->hiddenLabel()
                                            ->image()
                                            ->imageEditor()
                                            ->previewable()
                                            ->openable()
                                            ->downloadable()
                                            ->visibility('public')
                                            ->storeFileNamesIn('filename')
                                            ->helperText('Add an optional image for the unit.'),
                                    ]),
                            ]),
                        Tab::make('Roster')
                            ->icon(Heroicon::OutlinedQueueList)
                            ->schema([
                                Toggle::make('hidden')
                                    ->helperText('Hide this unit from the roster.')
                                    ->required(),
                                IconPicker::make('icon')
                                    ->helperText(new HtmlString('An optional icon for the unit. A list of icons can be found <a href="https://heroicons.com/" target="_blank" class="underline">here</a>.')),
                                RichEditor::make('empty')
                                    ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                                    ->label('Empty Message')
                                    ->helperText('Display a message when no members or slots occupy the unit.')
                                    ->nullable()
                                    ->maxLength(65535)
                                    ->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->emptyStateIcon(Heroicon::OutlinedHome)
            ->emptyStateDescription('Units organize members into your chain of command. Add your first unit to start building the roster.')
            ->columns([
                TextColumn::make('name')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('parent.name')
                    ->label('Parent Unit')
                    ->placeholder('Top Level')
                    ->sortable(),
                ImageColumn::make('image.path')
                    ->placeholder('No Image')
                    ->label('Image'),
                TextColumn::make('leaders')
                    ->state(fn (Unit $record): array => ChainOfCommandService::leaders($record)->pluck('name')->all())
                    ->placeholder('None')
                    ->badge()
                    ->color('brass'),
                TextColumn::make('description')
                    ->placeholder('No Description')
                    ->formatStateUsing(fn (?string $state): string => Str::limit($state))
                    ->html()
                    ->wrap()
                    ->sortable()
                    ->searchable(),
                ToggleColumn::make('hidden')
                    ->sortable(),
                IconColumn::make('icon')
                    ->placeholder('No Icon')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->sortable(),
            ])
            ->recordClasses(fn (?Unit $record): ?string => match ($record->hidden) {
                true => 'border-s-2! border-s-red-600!',
                default => null,
            })
            ->groups(['hidden'])
            ->filters([
                TernaryFilter::make('hidden'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(UnitExporter::class)
                    ->icon(Heroicon::OutlinedDocumentArrowDown),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('order')
            ->reorderable('order');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                VisibleScope::class,
                HiddenScope::class,
            ]);
    }

    public static function getRelations(): array
    {
        return [
            SlotsRelationManager::class,
        ];
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListUnits::route('/'),
            'create' => CreateUnit::route('/create'),
            'edit' => EditUnit::route('/{record}/edit'),
        ];
    }

    /**
     * @param  Unit  $record
     */
    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->name;
    }

    /**
     * @param  Unit  $record
     * @return string[]
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (blank($record->description)) {
            return [];
        }

        return [
            Str::of($record->description)->stripTags()->limit()->squish()->toString(),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'description'];
    }
}
