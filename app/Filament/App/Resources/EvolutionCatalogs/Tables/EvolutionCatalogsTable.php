<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\EvolutionCatalogs\Tables;

use App\Filament\Exports\EvolutionCatalogExporter;
use App\Models\Enums\EvolutionRecordType;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportBulkAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class EvolutionCatalogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->emptyStateIcon(Heroicon::OutlinedRectangleStack)
            ->emptyStateHeading('No catalog entries yet')
            ->emptyStateDescription('Catalog entries pre-fill an evolution when it is scheduled. Add one to start.')
            ->columns([
                TextColumn::make('name')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('objective')
                    ->placeholder('No Objective')
                    ->limit()
                    ->wrap()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('description')
                    ->placeholder('No Description')
                    ->formatStateUsing(fn (?string $state): string => Str::limit($state))
                    ->html()
                    ->wrap()
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('default_duration_minutes')
                    ->label('Default Duration')
                    ->placeholder('None')
                    ->suffix(' minutes')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('record_type')
                    ->label('Record Produced')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'record_type',
                        collect(EvolutionRecordType::cases())
                            ->filter(fn (EvolutionRecordType $type): bool => Str::contains(
                                $type->getLabel(),
                                $search,
                                ignoreCase: true,
                            ))
                            ->map(fn (EvolutionRecordType $type): string => $type->value),
                    )),
                TextColumn::make('record_text')
                    ->label('Default Record Text')
                    ->placeholder('None')
                    ->formatStateUsing(fn (?string $state): string => Str::limit($state))
                    ->html()
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('competencies.name')
                    ->placeholder('None')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('credentials.name')
                    ->placeholder('None')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('record_type')
                    ->label('Record Produced')
                    ->options(EvolutionRecordType::class),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(EvolutionCatalogExporter::class)
                    ->icon(Heroicon::OutlinedDocumentArrowDown),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('order')
            ->reorderable('order');
    }
}
