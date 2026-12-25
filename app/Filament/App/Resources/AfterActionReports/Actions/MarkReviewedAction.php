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

class MarkReviewedAction extends Action
{
    use HandlesReportRefusals;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Mark Reviewed');
        $this->icon(Heroicon::OutlinedCheckCircle);
        $this->color('success');
        $this->visible(fn (AfterActionReport $record): bool => (bool) Auth::user()?->can('review', $record));

        $this->requiresConfirmation();
        $this->modalHeading('Mark Reviewed');
        $this->modalDescription('The author is told you have read and accepted this After-Action Report.');
        $this->modalSubmitActionLabel('Mark Reviewed');

        $this->schema([
            Textarea::make('comment')
                ->helperText('Optional. Sent to the author with the review.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
        ]);

        $this->action(function (AfterActionReport $record, array $data): void {
            static::run('Report Not Reviewed', function () use ($record, $data): void {
                AfterActionReportService::review(static::user(), $record, data_get($data, 'comment'));

                Notification::make()
                    ->title('The After-Action Report has been marked reviewed.')
                    ->success()
                    ->send();
            });
        });
    }

    public static function getDefaultName(): ?string
    {
        return 'markReviewed';
    }
}
