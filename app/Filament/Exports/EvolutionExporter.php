<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\Evolution;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

class EvolutionExporter extends Exporter
{
    protected static ?string $model = Evolution::class;

    /**
     * @return ExportColumn[]
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('event.name')
                ->label('Name'),
            ExportColumn::make('starts')
                ->state(fn (Evolution $record): ?string => $record->startsAt()?->toDateTimeString()),
            ExportColumn::make('ends')
                ->state(fn (Evolution $record): ?string => $record->endsAt()?->toDateTimeString()),
            ExportColumn::make('event.location')
                ->label('Location'),
            ExportColumn::make('units.name')
                ->label('Participating Units'),
            ExportColumn::make('catalogEntry.name')
                ->label('Catalog Entry'),
            ExportColumn::make('objective'),
            ExportColumn::make('report_mode'),
            ExportColumn::make('record_type'),
            ExportColumn::make('record_text'),
            ExportColumn::make('author.name')
                ->label('Scheduled By'),
            ExportColumn::make('created_at'),
            ExportColumn::make('updated_at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your evolution export has completed and '
            .Number::format($export->successful_rows).' '
            .str('row')->plural($export->successful_rows).' exported.';

        if (($failedRowsCount = $export->getFailedRowsCount()) !== 0) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
