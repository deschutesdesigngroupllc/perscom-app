<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Pages;

use App\Filament\App\Resources\EventResource;
use App\Filament\App\Resources\Evolutions\EvolutionResource;
use App\Models\Evolution;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewEvolution extends ViewRecord
{
    protected static string $resource = EvolutionResource::class;

    /**
     * @return Action[]
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('openEvent')
                ->label('Open Event')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->url(fn (Evolution $record): string => EventResource::getUrl('view', ['record' => $record->event_id])),
            EditAction::make(),
            DeleteAction::make(),
        ];
    }
}
