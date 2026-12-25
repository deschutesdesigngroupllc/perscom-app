<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Pages;

use App\Exceptions\EvolutionAuthorityException;
use App\Filament\App\Resources\Evolutions\EvolutionResource;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionForm;
use App\Models\Evolution;
use App\Models\User;
use App\Services\EvolutionService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;

class EditEvolution extends EditRecord
{
    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected static string $resource = EvolutionResource::class;

    /**
     * @return array<int, ViewAction|DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Evolution $evolution */
        $evolution = $this->getRecord();

        return [
            ...$data,
            ...Arr::only($evolution->event?->attributesToArray() ?? [], EvolutionForm::EVENT_FIELDS),
            'starts' => $evolution->startsAt(),
            'ends' => $evolution->endsAt(),
            'units' => $evolution->units->modelKeys(),
        ];
    }

    /**
     * @param  Evolution  $record
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when the member may not act for a named unit
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $user */
        $user = Auth::user();

        try {
            if (Arr::has($data, 'units')) {
                EvolutionService::syncUnits($user, $record, Arr::wrap($data['units']));
            }
        } catch (EvolutionAuthorityException $exception) {
            Notification::make()
                ->title('Evolution Not Saved')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            throw new Halt()->rollBackDatabaseTransaction();
        }

        if (blank($record->event_occurrence_id)) {
            $record->event?->update([
                ...Arr::only($data, ['name', 'calendar_id', 'location']),
                'starts' => Date::parse($data['starts']),
                'ends' => Date::parse($data['ends']),
            ]);
        }

        $record->update(Arr::only($data, [
            'evolution_catalog_id',
            'objective',
            'report_mode',
            'record_type',
            'record_text',
        ]));

        return $record;
    }
}
