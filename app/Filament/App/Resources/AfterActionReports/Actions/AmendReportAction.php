<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Actions;

use App\Filament\App\Resources\AfterActionReports\Actions\Concerns\HandlesReportRefusals;
use App\Filament\App\Resources\AfterActionReports\Schemas\AfterActionReportForm;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Evolution;
use App\Models\User;
use App\Services\AfterActionReportService;
use App\Services\EvolutionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

class AmendReportAction extends Action
{
    use HandlesReportRefusals;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Amend Report');
        $this->icon(Heroicon::OutlinedPencilSquare);
        $this->visible(fn (AfterActionReport $record): bool => (bool) Auth::user()?->can('amend', $record));

        $this->slideOver();
        $this->modalHeading('Amend Report');
        $this->modalDescription(fn (AfterActionReport $record): string => static::description($record));
        $this->modalSubmitActionLabel('Amend Report');

        $this->fillForm(fn (AfterActionReport $record): array => [
            ...$record->only(AfterActionReport::SECTIONS),
            'roll' => AfterActionReportForm::rollRows(
                $record->roll()->get()->mapWithKeys(fn (AfterActionReportRoll $entry): array => [
                    (int) $entry->user_id => $entry->state,
                ])->all(),
                static::expectedMemberIds($record),
            ),
        ]);

        $this->schema([
            ...AfterActionReportForm::sections(),
            AfterActionReportForm::roll(submitted: true),
        ]);

        $this->action(function (AfterActionReport $record, array $data): void {
            static::run('Report Not Amended', function () use ($record, $data): void {
                AfterActionReportService::amend(
                    static::user(),
                    $record,
                    Arr::only($data, AfterActionReport::SECTIONS),
                    AfterActionReportForm::rollFrom($data),
                );

                Notification::make()
                    ->title('The After-Action Report has been amended.')
                    ->success()
                    ->send();
            });
        });
    }

    public static function getDefaultName(): ?string
    {
        return 'amendReport';
    }

    protected static function description(AfterActionReport $record): string
    {
        return $record->status === AfterActionReportStatus::RETURNED
            ? 'Correct the report and the roll, and the report is submitted again when you save.'
            : 'Correct the report and the roll, and each change is logged on the report.';
    }

    /**
     * Get the members who cannot be taken off the report's roll.
     *
     * @return list<int>
     */
    protected static function expectedMemberIds(AfterActionReport $record): array
    {
        $evolution = $record->evolution;

        if (! $evolution instanceof Evolution) {
            return [];
        }

        return EvolutionService::expectedMembers($evolution, $record->unit)
            ->map(fn (User $member): int => (int) $member->getKey())
            ->values()
            ->all();
    }
}
