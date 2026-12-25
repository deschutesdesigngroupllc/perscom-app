<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Actions;

use App\Exceptions\AfterActionReportException;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Services\AfterActionReportService;
use App\Services\DerivedRecordService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Throwable;

use function sprintf;

class FileAfterActionReportAction extends Action
{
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
            Textarea::make('objective')
                ->helperText('What the evolution set out to achieve.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
            Textarea::make('summary')
                ->helperText('What happened, in the order it happened.')
                ->nullable()
                ->rows(5)
                ->maxLength(65535),
            Textarea::make('sustain')
                ->helperText('What went well and should be repeated.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
            Textarea::make('improve')
                ->helperText('What should change next time.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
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
            Repeater::make('roll')
                ->helperText('Mark each member Present, Excused, or Absent before submitting.')
                ->table([
                    TableColumn::make('Member'),
                    TableColumn::make('Status'),
                ])
                ->compact()
                ->schema([
                    Hidden::make('expected')
                        ->default(false),
                    Select::make('user_id')
                        ->label('Member')
                        ->options(fn (): array => static::memberOptions())
                        ->searchable()
                        ->required()
                        ->distinct()
                        ->disabled(fn (Get $get): bool => $get->boolean('expected'))
                        ->dehydrated(),
                    ToggleButtons::make('state')
                        ->label('Status')
                        ->options(RollState::class)
                        ->inline(),
                ])
                ->addActionLabel('Add Member')
                ->reorderable(false)
                ->deleteAction(fn (Action $action): Action => $action->hidden(
                    fn (array $arguments, Repeater $component): bool => (bool) data_get(
                        $component->getRawState(),
                        sprintf('%s.expected', $arguments['item'] ?? ''),
                        false,
                    ),
                ))
                ->defaultItems(0),
        ]);

        $this->extraModalFooterActions([
            Action::make('submitAfterActionReport')
                ->label('Submit')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Submit After-Action Report')
                ->modalDescription(
                    'The roll is recorded as attendance, the next leader up is notified, and the report can no '
                    .'longer be changed.',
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

        $names = User::query()->whereKey(array_keys($roll))->orderBy('name')->orderBy('id')->pluck('name', 'id');

        return [
            'unit_id' => $unit?->getKey(),
            'objective' => $evolution->objective,
            ...$evolution->only(static::RECORD_FIELDS),
            ...($report?->only(AfterActionReport::SECTIONS) ?? []),
            'roll' => $names->keys()
                ->map(fn (int $userId): array => [
                    'user_id' => $userId,
                    'state' => $roll[$userId] ?? null,
                    'expected' => Arr::has($expected, $userId),
                ])
                ->all(),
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
            collect(data_get($data, 'roll', []))
                ->filter(fn (array $entry): bool => filled($entry['user_id'] ?? null))
                ->mapWithKeys(fn (array $entry): array => [(int) $entry['user_id'] => $entry['state'] ?? null])
                ->all(),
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

    /**
     * Run the callback, telling the member why a report was refused.
     *
     * @param  callable(): void  $callback
     *
     * @throws Halt when the report is refused
     * @throws Throwable when the report cannot be saved
     */
    protected static function run(string $title, callable $callback): void
    {
        try {
            $callback();
        } catch (AfterActionReportException $exception) {
            Notification::make()
                ->title($title)
                ->body($exception->getMessage())
                ->danger()
                ->send();

            throw new Halt;
        }
    }

    /**
     * @throws Halt when nobody is signed in
     */
    protected static function user(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw new Halt;
        }

        return $user;
    }

    /**
     * @return array<int, string>
     */
    protected static function memberOptions(): array
    {
        return once(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all());
    }
}
