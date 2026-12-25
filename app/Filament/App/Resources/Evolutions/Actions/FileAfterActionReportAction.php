<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Actions;

use App\Exceptions\AfterActionReportException;
use App\Filament\App\Resources\AfterActionReports\Actions\Concerns\HandlesReportRefusals;
use App\Filament\App\Resources\AfterActionReports\Schemas\AfterActionReportForm;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Services\AfterActionReportService;
use App\Services\DerivedRecordService;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Throwable;

class FileAfterActionReportAction extends Action
{
    use HandlesReportRefusals;

    /**
     * The fields that say which record the evolution produces.
     *
     * @var list<string>
     */
    protected const array RECORD_FIELDS = ['record_type', 'record_text'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('File After-Action Report');
        $this->icon(Heroicon::OutlinedClipboardDocumentList);
        $this->visible(fn (Evolution $record): bool => static::canFile($record));

        $this->slideOver();
        $this->modalHeading('File After-Action Report');
        $this->modalDescription('Record what happened at the evolution and account for each member on the roll.');
        $this->modalSubmitActionLabel('Save Draft');

        $this->fillForm(fn (Evolution $record): array => static::reportData(
            $record,
            static::openUnits($record)->first(),
        ));

        $this->schema([
            Select::make('unit_id')
                ->helperText('The unit this report accounts for.')
                ->options(fn (Evolution $record): array => static::openUnits($record)->pluck('name', 'id')->all())
                ->visible(fn (Evolution $record): bool => $record->report_mode === EvolutionReportMode::PER_UNIT)
                ->required()
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(function (Evolution $record, Set $set, mixed $state): void {
                    collect(static::reportData($record, Unit::query()->find($state)))
                        ->except(['unit_id', ...static::RECORD_FIELDS])
                        ->each(fn (mixed $value, string $field): mixed => $set($field, $value));
                }),
            ...AfterActionReportForm::sections(),
            ToggleButtons::make('record_type')
                ->label('Record Produced')
                ->helperText(fn (Evolution $record): string => static::recordIsLocked($record)
                    ? 'Set by the first report submitted for this evolution.'
                    : 'The record members marked Present receive.')
                ->options(EvolutionRecordType::class)
                ->inline()
                ->required()
                ->live()
                ->disabled(fn (Evolution $record): bool => static::recordIsLocked($record)),
            RichEditor::make('record_text')
                ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                ->helperText(fn (Evolution $record): string => static::recordIsLocked($record)
                    ? 'Set by the first report submitted for this evolution.'
                    : 'The text each record starts with.')
                ->nullable()
                ->maxLength(65535)
                ->visible(fn (Get $get): bool => static::producesRecord($get))
                ->disabled(fn (Evolution $record): bool => static::recordIsLocked($record)),
            AfterActionReportForm::roll(),
        ]);

        $this->extraModalFooterActions([
            Action::make('submitAfterActionReport')
                ->label('Submit')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Submit After-Action Report')
                ->modalDescription(
                    'The roll is recorded as attendance, the next leader up is notified, and later changes are '
                    .'logged as amendments.',
                )
                ->modalSubmitActionLabel('Submit')
                ->cancelParentActions()
                ->action(function (Evolution $record, Action $parentAction): void {
                    static::run('Report Not Submitted', function () use ($record, $parentAction): void {
                        $user = static::user();
                        $report = static::persist($user, $record, $parentAction->getValidatedData());

                        AfterActionReportService::submit($user, $report);

                        Notification::make()
                            ->title('The After-Action Report has been submitted.')
                            ->success()
                            ->send();
                    });
                }),
        ]);

        $this->action(function (Evolution $record, array $data): void {
            static::run('Draft Not Saved', function () use ($record, $data): void {
                static::persist(static::user(), $record, $data);

                Notification::make()
                    ->title('The draft has been saved.')
                    ->success()
                    ->send();
            });
        });
    }

    public static function getDefaultName(): ?string
    {
        return 'fileAfterActionReport';
    }

    /**
     * Determine whether the member has a report of the evolution left to file.
     */
    public static function canFile(Evolution $evolution): bool
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $evolution->requiresReport() || $evolution->isCancelled()) {
            return false;
        }

        if ($evolution->report_mode === EvolutionReportMode::PER_UNIT) {
            return static::openUnits($evolution)->isNotEmpty();
        }

        return AfterActionReportService::canFile($user, $evolution)
            && static::isOpen(AfterActionReportService::reportFor($evolution));
    }

    /**
     * Get the units the member may file for that have no submitted report.
     *
     * @return Collection<int, Unit>
     */
    protected static function openUnits(Evolution $evolution): Collection
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return new Collection;
        }

        return AfterActionReportService::fileableUnits($user, $evolution)
            ->filter(fn (Unit $unit): bool => static::isOpen(AfterActionReportService::reportFor($evolution, $unit)))
            ->values();
    }

    /**
     * Determine whether the report is still to be started or finished.
     */
    protected static function isOpen(?AfterActionReport $report): bool
    {
        return ! $report instanceof AfterActionReport || $report->isDraft();
    }

    /**
     * Get the draft to resume, or what a new report starts with.
     *
     * @return array<string, mixed>
     */
    protected static function reportData(Evolution $evolution, ?Unit $unit): array
    {
        $report = AfterActionReportService::reportFor($evolution, $unit);
        $expected = AfterActionReportService::expectedRoll($evolution, $unit);

        $roll = $report instanceof AfterActionReport
            ? $report->roll->mapWithKeys(fn (AfterActionReportRoll $entry): array => [
                (int) $entry->user_id => $entry->state,
            ])->all()
            : $expected;

        return [
            'unit_id' => $unit?->getKey(),
            'objective' => $evolution->objective,
            ...$evolution->only(static::RECORD_FIELDS),
            ...($report?->only(AfterActionReport::SECTIONS) ?? []),
            'roll' => AfterActionReportForm::rollRows($roll, array_keys($expected)),
        ];
    }

    /**
     * Start or resume the draft and save what the member entered.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AfterActionReportException when the report cannot be started or changed
     * @throws Throwable when the report cannot be saved
     */
    protected static function persist(User $user, Evolution $evolution, array $data): AfterActionReport
    {
        $unit = $evolution->report_mode === EvolutionReportMode::PER_UNIT
            ? Unit::query()->find(data_get($data, 'unit_id'))
            : null;

        $report = AfterActionReportService::reportFor($evolution, $unit)
            ?? AfterActionReportService::start($user, $evolution, $unit);

        if (! $user->can('update', $report)) {
            throw $report->isDraft()
                ? AfterActionReportException::cannotFile($unit)
                : AfterActionReportException::notADraft();
        }

        $recordType = data_get($data, 'record_type');

        if ($recordType instanceof EvolutionRecordType) {
            DerivedRecordService::chooseRecord($evolution, $recordType, data_get($data, 'record_text'));
        }

        return AfterActionReportService::save(
            $report,
            Arr::only($data, AfterActionReport::SECTIONS),
            AfterActionReportForm::rollFrom($data),
        );
    }

    /**
     * Determine whether a submitted report has settled the record produced.
     */
    protected static function recordIsLocked(Evolution $evolution): bool
    {
        return once(fn (): bool => DerivedRecordService::recordIsLocked($evolution));
    }

    protected static function producesRecord(Get $get): bool
    {
        $type = $get->enum('record_type', EvolutionRecordType::class, isNullable: true);

        return $type instanceof EvolutionRecordType && $type !== EvolutionRecordType::NONE;
    }
}
