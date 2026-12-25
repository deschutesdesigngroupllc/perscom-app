<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Actions;

use App\Filament\App\Resources\AfterActionReports\Actions\Concerns\HandlesReportRefusals;
use App\Models\AfterActionReport;
use App\Services\AfterActionReportService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ReturnForCorrectionAction extends Action
{
    use HandlesReportRefusals;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Return for Correction');
        $this->icon(Heroicon::OutlinedArrowUturnLeft);
        $this->color('warning');
        $this->visible(
            fn (AfterActionReport $record): bool => (bool) Auth::user()?->can('returnForCorrection', $record),
        );

        $this->requiresConfirmation();
        $this->modalHeading('Return for Correction');
        $this->modalDescription(
            'The author is asked to amend this After-Action Report, and the attendance and records it '
            .'produced are kept.',
        );
        $this->modalSubmitActionLabel('Return for Correction');

        $this->schema([
            Textarea::make('reason')
                ->helperText('What the author needs to correct.')
                ->required()
                ->rows(3)
                ->maxLength(65535),
        ]);

        $this->action(function (AfterActionReport $record, array $data): void {
            static::run('Report Not Returned', function () use ($record, $data): void {
                AfterActionReportService::returnForCorrection(
                    static::user(),
                    $record,
                    (string) data_get($data, 'reason'),
                );

                Notification::make()
                    ->title('The After-Action Report has been returned for correction.')
                    ->success()
                    ->send();
            });
        });
    }

    public static function getDefaultName(): ?string
    {
        return 'returnForCorrection';
    }
}
