<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Schemas;

use App\Data\Evolutions\ScheduleEvolutionData;
use App\Forms\Components\Schedule;
use App\Models\Calendar;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\NotificationChannel;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\EvolutionSeries;
use App\Models\Unit;
use App\Models\User;
use App\Services\ChainOfCommandService;
use App\Services\DerivedRecordService;
use App\Services\EvolutionService;
use App\Services\UserSettingsService;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;

class EvolutionForm
{
    /**
     * The form fields that are kept on the event the evolution decorates.
     *
     * @var list<string>
     */
    public const array EVENT_FIELDS = ['name', 'calendar_id', 'starts', 'ends', 'location'];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->columnSpanFull()
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Evolution')
                            ->icon(Heroicon::OutlinedFlag)
                            ->schema([
                                Select::make('evolution_catalog_id')
                                    ->label('Catalog Entry')
                                    ->helperText('Pick an entry to pre-fill the evolution, or leave blank for ad hoc.')
                                    ->placeholder('Ad hoc')
                                    ->options(fn (): array => static::catalogOptions())
                                    ->searchable()
                                    ->nullable()
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                        static::fillFromCatalog($get, $set, $state);
                                    })
                                    ->columnSpanFull(),
                                TextInput::make('name')
                                    ->helperText('The name of the evolution, shown on the calendar.')
                                    ->disabled(fn (?Evolution $record): bool => static::isOneDateOfSeries($record))
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                Textarea::make('objective')
                                    ->helperText('What the evolution sets out to achieve.')
                                    ->nullable()
                                    ->rows(3)
                                    ->maxLength(65535)
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Schedule')
                            ->icon(Heroicon::OutlinedCalendarDays)
                            ->columns()
                            ->schema([
                                Select::make('calendar_id')
                                    ->label('Calendar')
                                    ->helperText('The calendar the evolution appears on.')
                                    ->disabled(fn (?Evolution $record): bool => static::isOneDateOfSeries($record))
                                    ->options(fn (): array => static::calendarOptions())
                                    ->searchable()
                                    ->required(),
                                TextInput::make('location')
                                    ->helperText('Where the evolution takes place.')
                                    ->disabled(fn (?Evolution $record): bool => static::isOneDateOfSeries($record))
                                    ->placeholder('No location')
                                    ->nullable()
                                    ->maxLength(255),
                                DateTimePicker::make('starts')
                                    ->helperText('The date and time the evolution starts.')
                                    ->timezone(fn (): string => UserSettingsService::timezone())
                                    ->default(now()->addHour()->startOfHour())
                                    ->seconds(false)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(static::fillScheduleStart(...))
                                    ->disabled(fn (?Evolution $record): bool => static::isOneDateOfSeries($record))
                                    ->required(),
                                DateTimePicker::make('ends')
                                    ->helperText('The date and time the evolution ends.')
                                    ->timezone(fn (): string => UserSettingsService::timezone())
                                    ->default(now()->addHours(2)->startOfHour())
                                    ->seconds(false)
                                    ->afterOrEqual('starts')
                                    ->disabled(fn (?Evolution $record): bool => static::isOneDateOfSeries($record))
                                    ->required(),
                                Toggle::make('repeats')
                                    ->helperText('Schedule the evolution on every date of a repeating event.')
                                    ->default(false)
                                    ->live()
                                    ->visibleOn('create')
                                    ->columnSpanFull(),
                                Schedule::make(startHidden: true, relationship: false)
                                    ->visible(fn (Get $get, string $operation): bool => $operation === 'create'
                                        && $get->boolean('repeats')),
                                TextInput::make('lookahead_days')
                                    ->label('Schedule Ahead')
                                    ->helperText('How many days ahead an evolution is made for each date.')
                                    ->suffix('days')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(365)
                                    ->default(EvolutionSeries::DEFAULT_LOOKAHEAD_DAYS)
                                    ->required()
                                    ->visible(fn (Get $get, string $operation): bool => $operation === 'create'
                                        && $get->boolean('repeats')),
                            ]),
                        Tab::make('Units')
                            ->icon(Heroicon::OutlinedUserGroup)
                            ->schema([
                                Select::make('units')
                                    ->label('Participating Units')
                                    ->validationAttribute('participating units')
                                    ->helperText('The units taking part. Their sub-units are included.')
                                    ->options(fn (): array => static::unitOptions())
                                    ->disabled(fn (?Evolution $record): bool => ! static::canChangeUnits($record))
                                    ->multiple()
                                    ->searchable()
                                    ->required(),
                                ToggleButtons::make('report_mode')
                                    ->label('After-Action Reports')
                                    ->helperText('Who files an After-Action Report for the evolution.')
                                    ->options(EvolutionReportMode::class)
                                    ->default(EvolutionReportMode::PER_UNIT)
                                    ->inline()
                                    ->required(),
                                CheckboxList::make('announcement_channels')
                                    ->label('Announce In')
                                    ->helperText('Also post the evolution to your connected channels.')
                                    ->options(fn (): array => static::announcementChannelOptions())
                                    ->visible(fn (string $operation): bool => $operation === 'create'
                                        && filled(static::announcementChannelOptions())),
                            ]),
                        Tab::make('Record')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->schema([
                                ToggleButtons::make('record_type')
                                    ->label('Record Produced')
                                    ->helperText(fn (?Evolution $record): string => static::recordIsLocked($record)
                                        ? 'Set by the first report submitted for this evolution.'
                                        : 'The record members marked Present receive.')
                                    ->options(EvolutionRecordType::class)
                                    ->default(EvolutionRecordType::NONE)
                                    ->inline()
                                    ->required()
                                    ->live()
                                    ->disabled(fn (?Evolution $record): bool => static::recordIsLocked($record)),
                                RichEditor::make('record_text')
                                    ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                                    ->helperText(fn (?Evolution $record): string => static::recordIsLocked($record)
                                        ? 'Set by the first report submitted for this evolution.'
                                        : 'The text each record starts with.')
                                    ->nullable()
                                    ->maxLength(65535)
                                    ->visible(fn (Get $get): bool => static::producesRecord($get))
                                    ->disabled(fn (?Evolution $record): bool => static::recordIsLocked($record)),
                            ]),
                    ]),
            ]);
    }

    /**
     * Get the fields of the plan a repeating event makes its evolutions from.
     *
     * @return array<int, Select|Textarea|TextInput|ToggleButtons|RichEditor>
     */
    public static function seriesComponents(): array
    {
        return [
            Select::make('evolution_catalog_id')
                ->label('Catalog Entry')
                ->helperText('The entry each evolution is made from, or leave blank for ad hoc.')
                ->placeholder('Ad hoc')
                ->options(fn (): array => static::catalogOptions())
                ->searchable()
                ->nullable(),
            Textarea::make('objective')
                ->helperText('What each evolution sets out to achieve.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
            Select::make('units')
                ->label('Participating Units')
                ->validationAttribute('participating units')
                ->helperText('The units taking part. Their sub-units are included.')
                ->options(fn (): array => static::unitOptions())
                ->multiple()
                ->searchable()
                ->required(),
            ToggleButtons::make('report_mode')
                ->label('After-Action Reports')
                ->helperText('Who files an After-Action Report for each evolution.')
                ->options(EvolutionReportMode::class)
                ->inline()
                ->required(),
            ToggleButtons::make('record_type')
                ->label('Record Produced')
                ->helperText('The record members marked Present receive.')
                ->options(EvolutionRecordType::class)
                ->inline()
                ->required()
                ->live(),
            RichEditor::make('record_text')
                ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                ->helperText('The text each record starts with.')
                ->nullable()
                ->maxLength(65535)
                ->visible(fn (Get $get): bool => static::producesRecord($get)),
            TextInput::make('lookahead_days')
                ->label('Schedule Ahead')
                ->helperText('How many days ahead an evolution is made for each date.')
                ->suffix('days')
                ->numeric()
                ->integer()
                ->minValue(1)
                ->maxValue(365)
                ->required(),
        ];
    }

    /**
     * Build the scheduling input from the submitted form state.
     *
     * @param  array<string, mixed>  $data
     */
    public static function scheduleData(array $data): ScheduleEvolutionData
    {
        return ScheduleEvolutionData::from([
            ...Arr::except($data, ['starts', 'ends']),
            'starts' => Date::parse($data['starts']),
            'ends' => Date::parse($data['ends']),
        ]);
    }

    /**
     * Get the units the member may schedule for, keyed by ID.
     *
     * @return array<int, string>
     */
    public static function unitOptions(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        return Unit::query()
            ->when(
                ! ChainOfCommandService::isStaff($user),
                fn ($query) => $query->whereIn('id', ChainOfCommandService::unitIdsFor($user)),
            )
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    protected static function catalogOptions(): array
    {
        return EvolutionCatalog::query()->ordered()->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    protected static function calendarOptions(): array
    {
        return Calendar::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * Pre-fill the evolution from the chosen catalog entry.
     */
    protected static function fillFromCatalog(Get $get, Set $set, mixed $state): void
    {
        $entry = filled($state) ? EvolutionCatalog::query()->find($state) : null;

        if (! $entry instanceof EvolutionCatalog) {
            return;
        }

        $set('name', $entry->name);
        $set('objective', $entry->objective);
        $set('record_type', $entry->record_type);
        $set('record_text', $entry->record_text);

        if (filled($entry->default_duration_minutes) && $get->filled('starts')) {
            $set('ends', Date::parse($get('starts'))->addMinutes($entry->default_duration_minutes)->toDateTimeString());
        }
    }

    /**
     * Keep the repeat pattern starting when the evolution starts.
     */
    protected static function fillScheduleStart(Set $set, DateTimePicker $component, mixed $state): void
    {
        if (blank($state)) {
            return;
        }

        $set('schedule.start', Date::parse($state)
            ->shiftTimezone($component->getTimezone())
            ->setTimezone(config('app.timezone')));
    }

    /**
     * Determine whether the evolution is one date of a repeating event.
     *
     * Its name, place, and time belong to the event, which every other date shares.
     */
    protected static function isOneDateOfSeries(?Evolution $evolution): bool
    {
        return filled($evolution?->event_occurrence_id);
    }

    /**
     * Determine whether the member may change the units named on the evolution.
     */
    protected static function canChangeUnits(?Evolution $evolution): bool
    {
        $user = Auth::user();

        if (! $evolution instanceof Evolution || ! $user instanceof User) {
            return true;
        }

        return ChainOfCommandService::isStaff($user) || EvolutionService::canActFor($evolution, $user);
    }

    /**
     * Get the connected organization channels an evolution can be announced in.
     *
     * @return array<string, string|null>
     */
    protected static function announcementChannelOptions(): array
    {
        return collect(NotificationChannel::cases())
            ->filter(fn (NotificationChannel $channel): bool => $channel->isOrganizationWide())
            ->filter(fn (NotificationChannel $channel): bool => $channel->getEnabled())
            ->mapWithKeys(fn (NotificationChannel $channel): array => [$channel->value => $channel->getLabel()])
            ->all();
    }

    /**
     * Determine whether a submitted report has settled the record produced.
     */
    protected static function recordIsLocked(?Evolution $evolution): bool
    {
        return $evolution instanceof Evolution
            && once(fn (): bool => DerivedRecordService::recordIsLocked($evolution));
    }

    protected static function producesRecord(Get $get): bool
    {
        $type = $get->enum('record_type', EvolutionRecordType::class, isNullable: true);

        return $type instanceof EvolutionRecordType && $type !== EvolutionRecordType::NONE;
    }
}
