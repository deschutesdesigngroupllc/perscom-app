<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Pages;

use App\Exceptions\EvolutionAuthorityException;
use App\Filament\App\Resources\Evolutions\Actions\FileAfterActionReportAction;
use App\Filament\App\Resources\Evolutions\EvolutionResource;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionForm;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionInfolist;
use App\Models\Evolution;
use App\Models\EvolutionSeries;
use App\Models\User;
use App\Services\EvolutionService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Throwable;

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
                ->url(fn (Evolution $record): string => EvolutionInfolist::eventUrl($record)),
            FileAfterActionReportAction::make(),
            Action::make('editSeries')
                ->label('Edit Series')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (Evolution $record): bool => $this->canChangeSeries($record, 'update'))
                ->slideOver()
                ->modalHeading('Edit Series')
                ->modalDescription('Changes apply to the dates that have no evolution yet.')
                ->modalSubmitActionLabel('Save Series')
                ->fillForm(fn (Evolution $record): array => $this->seriesFormData($record))
                ->schema(EvolutionForm::seriesComponents())
                ->action(function (Evolution $record, Action $action, array $data): void {
                    $this->saveSeries($record, $action, $data);
                }),
            EditAction::make(),
            DeleteAction::make(),
            Action::make('removeSeries')
                ->label('Remove Series')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Evolution $record): bool => $this->canChangeSeries($record, 'delete'))
                ->requiresConfirmation()
                ->modalHeading('Remove Series')
                ->modalDescription('No more evolutions will be made for this event. The ones already made are kept.')
                ->modalSubmitActionLabel('Remove Series')
                ->successNotificationTitle('The series has been removed.')
                ->action(function (Evolution $record, Action $action): void {
                    EvolutionInfolist::series($record)?->delete();
                    $record->event?->unsetRelation('evolutionSeries');

                    $action->success();
                }),
        ];
    }

    /**
     * Determine whether the member may change the evolution's series.
     */
    protected function canChangeSeries(Evolution $evolution, string $ability): bool
    {
        $series = EvolutionInfolist::series($evolution);

        return $series instanceof EvolutionSeries && (bool) Auth::user()?->can($ability, $series);
    }

    /**
     * @return array<string, mixed>
     */
    protected function seriesFormData(Evolution $evolution): array
    {
        $series = EvolutionInfolist::series($evolution);

        if (! $series instanceof EvolutionSeries) {
            return [];
        }

        return [
            ...$series->only(EvolutionService::SERIES_FIELDS),
            'units' => $series->units->modelKeys(),
        ];
    }

    /**
     * Save the series plan, or say which unit the member may not act for.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when the member may not act for a named unit
     * @throws Throwable when an evolution cannot be saved
     */
    protected function saveSeries(Evolution $evolution, Action $action, array $data): void
    {
        $series = EvolutionInfolist::series($evolution);
        $user = Auth::user();

        if (! $series instanceof EvolutionSeries || ! $user instanceof User) {
            return;
        }

        try {
            EvolutionService::updateSeries($user, $series, $data);
        } catch (EvolutionAuthorityException $exception) {
            Notification::make()
                ->title('Series Not Saved')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            throw new Halt;
        }

        Notification::make()
            ->title('The series has been saved.')
            ->success()
            ->send();
    }
}
