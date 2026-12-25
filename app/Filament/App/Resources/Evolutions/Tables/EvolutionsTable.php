<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Tables;

use App\Filament\Exports\EvolutionExporter;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Evolution;
use App\Services\UserSettingsService;
use Carbon\CarbonInterface;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ViewAction;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class EvolutionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->emptyStateIcon(Heroicon::OutlinedFlag)
            ->emptyStateDescription(
                'Evolutions put drills, exercises and callouts on a unit\'s calendar. Schedule your first evolution.',
            )
            ->columns([
                TextColumn::make('event.name')
                    ->label('Name')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('starts')
                    ->state(fn (Evolution $record): ?CarbonInterface => $record->startsAt())
                    ->dateTime('M j, Y g:i A')
                    ->timezone(fn (): string => UserSettingsService::timezone())
                    ->description(fn (Evolution $record): ?string => $record->isCancelled() ? 'Cancelled' : null)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => static::orderedByStart(
                        $query,
                        $direction,
                    )),
                TextColumn::make('event.location')
                    ->label('Location')
                    ->placeholder('None')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('units.name')
                    ->label('Participating Units')
                    ->placeholder('None')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('catalogEntry.name')
                    ->label('Catalog Entry')
                    ->placeholder('Ad hoc')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('objective')
                    ->placeholder('None')
                    ->limit()
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('report_mode')
                    ->label('After-Action Reports')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'report_mode',
                        static::valuesLabelled(EvolutionReportMode::cases(), $search),
                    )),
                TextColumn::make('record_type')
                    ->label('Record Produced')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'record_type',
                        static::valuesLabelled(EvolutionRecordType::cases(), $search),
                    )),
                TextColumn::make('author.name')
                    ->label('Scheduled By')
                    ->placeholder('None')
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('units')
                    ->label('Participating Unit')
                    ->relationship('units', 'name')
                    ->preload()
                    ->searchable(),
                SelectFilter::make('report_mode')
                    ->label('After-Action Reports')
                    ->options(EvolutionReportMode::class),
                SelectFilter::make('record_type')
                    ->label('Record Produced')
                    ->options(EvolutionRecordType::class),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(EvolutionExporter::class)
                    ->icon(Heroicon::OutlinedDocumentArrowDown),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort(fn (Builder $query): Builder => static::orderedByStart($query, 'desc'));
    }

    /**
     * Order the evolutions by their own date, or their event's.
     *
     * @param  Builder<Evolution>  $query
     * @return Builder<Evolution>
     */
    protected static function orderedByStart(Builder $query, string $direction): Builder
    {
        return $query->orderByStart($direction);
    }

    /**
     * Get the stored values of the cases whose label contains the search term.
     *
     * @param  array<int, EvolutionReportMode|EvolutionRecordType>  $cases
     * @return array<int, string>
     */
    protected static function valuesLabelled(array $cases, string $search): array
    {
        return collect($cases)
            ->filter(fn (HasLabel $case): bool => Str::contains((string) $case->getLabel(), $search, ignoreCase: true))
            ->map(fn (EvolutionReportMode|EvolutionRecordType $case): string => $case->value)
            ->values()
            ->all();
    }
}
