<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Pages;

use App\Exceptions\EvolutionAuthorityException;
use App\Filament\App\Resources\Evolutions\EvolutionResource;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionForm;
use App\Models\User;
use App\Services\EvolutionService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

class CreateEvolution extends CreateRecord
{
    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected static string $resource = EvolutionResource::class;

    protected static ?string $title = 'Schedule Evolution';

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when the member may not act for a named unit
     * @throws Throwable when the evolution cannot be saved
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = Auth::user();

        try {
            return EvolutionService::schedule($user, EvolutionForm::scheduleData($data));
        } catch (EvolutionAuthorityException $exception) {
            Notification::make()
                ->title('Evolution Not Scheduled')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            throw new Halt()->rollBackDatabaseTransaction();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'The evolution has been scheduled.';
    }
}
