<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Pages;

use App\Filament\App\Resources\AfterActionReports\Actions\AmendReportAction;
use App\Filament\App\Resources\AfterActionReports\Actions\MarkReviewedAction;
use App\Filament\App\Resources\AfterActionReports\Actions\ReturnForCorrectionAction;
use App\Filament\App\Resources\AfterActionReports\AfterActionReportResource;
use App\Filament\App\Resources\Evolutions\EvolutionResource;
use App\Models\AfterActionReport;
use App\Models\Evolution;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ViewAfterActionReport extends ViewRecord
{
    protected static string $resource = AfterActionReportResource::class;

    /**
     * @return Action[]
     */
    protected function getHeaderActions(): array
    {
        return [
            MarkReviewedAction::make(),
            ReturnForCorrectionAction::make(),
            AmendReportAction::make(),
            Action::make('openEvolution')
                ->label('Open Evolution')
                ->icon(Heroicon::OutlinedFlag)
                ->color('gray')
                ->visible(fn (AfterActionReport $record): bool => $record->evolution instanceof Evolution
                    && (bool) Auth::user()?->can('view', $record->evolution))
                ->url(fn (AfterActionReport $record): string => EvolutionResource::getUrl('view', [
                    'record' => $record->evolution_id,
                ])),
            DeleteAction::make(),
        ];
    }
}
