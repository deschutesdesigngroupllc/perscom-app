<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Tables;

use App\Filament\Exports\AfterActionReportExporter;
use App\Models\Enums\AfterActionReportStatus;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class AfterActionReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->emptyStateIcon(Heroicon::OutlinedClipboardDocumentList)
            ->emptyStateDescription(
                'After-Action Reports record what a unit did at an evolution and who was there. '
                .'File your first report from an evolution.',
            )
            ->columns([
                TextColumn::make('evolution.event.name')
                    ->label('Evolution')
                    ->placeholder('None')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('unit.name')
                    ->placeholder('Whole evolution')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->sortable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'status',
                        collect(AfterActionReportStatus::cases())
                            ->filter(fn (AfterActionReportStatus $status): bool => Str::contains(
                                $status->getLabel(),
                                $search,
                                ignoreCase: true,
                            ))
                            ->map(fn (AfterActionReportStatus $status): string => $status->value),
                    )),
                TextColumn::make('author.name')
                    ->placeholder('None')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('summary')
                    ->placeholder('None')
                    ->limit()
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('objective')
                    ->placeholder('None')
                    ->limit()
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sustain')
                    ->placeholder('None')
                    ->limit()
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('improve')
                    ->placeholder('None')
                    ->limit()
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('submittedBy.name')
                    ->placeholder('Not submitted')
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('submitted_at')
                    ->dateTime()
                    ->placeholder('Not submitted')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(AfterActionReportStatus::class),
                SelectFilter::make('unit')
                    ->relationship('unit', 'name')
                    ->preload()
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(AfterActionReportExporter::class)
                    ->icon(Heroicon::OutlinedDocumentArrowDown),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
