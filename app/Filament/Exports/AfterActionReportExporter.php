<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\AfterActionReport;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

class AfterActionReportExporter extends Exporter
{
    protected static ?string $model = AfterActionReport::class;

    /**
     * @return ExportColumn[]
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('evolution.event.name')
                ->label('Evolution'),
            ExportColumn::make('unit.name')
                ->label('Unit'),
            ExportColumn::make('status'),
            ExportColumn::make('objective'),
            ExportColumn::make('summary'),
            ExportColumn::make('sustain'),
            ExportColumn::make('improve'),
            ExportColumn::make('author.name')
                ->label('Author'),
            ExportColumn::make('submittedBy.name')
                ->label('Submitted By'),
            ExportColumn::make('submitted_at'),
            ExportColumn::make('reviewedBy.name')
                ->label('Reviewed By'),
            ExportColumn::make('reviewed_at'),
            ExportColumn::make('returnedBy.name')
                ->label('Returned By'),
            ExportColumn::make('returned_at'),
            ExportColumn::make('review_comment'),
            ExportColumn::make('created_at'),
            ExportColumn::make('updated_at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your After-Action Report export has completed and '
            .Number::format($export->successful_rows).' '
            .str('row')->plural($export->successful_rows).' exported.';

        if (($failedRowsCount = $export->getFailedRowsCount()) !== 0) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
