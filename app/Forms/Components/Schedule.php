<?php

declare(strict_types=1);

namespace App\Forms\Components;

use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Schedule as ScheduleModel;
use App\Services\ScheduleService;
use App\Services\UserSettingsService;
use Carbon\Month;
use Carbon\WeekDay;
use DateTimeInterface;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use RRule\RRule;

class Schedule
{
    /**
     * @var array<string, string>
     */
    protected const array WEEKDAYS = [
        'SU' => 'Sun',
        'MO' => 'Mon',
        'TU' => 'Tue',
        'WE' => 'Wed',
        'TH' => 'Thu',
        'FR' => 'Fri',
        'SA' => 'Sat',
    ];

    /**
     * @var array<int, string>
     */
    protected const array MONTHS = [
        1 => 'January',
        2 => 'February',
        3 => 'March',
        4 => 'April',
        5 => 'May',
        6 => 'June',
        7 => 'July',
        8 => 'August',
        9 => 'September',
        10 => 'October',
        11 => 'November',
        12 => 'December',
    ];

    /**
     * Build the fields that say how something repeats.
     *
     * Saves through the record's schedule relationship, or only holds state when it is turned off.
     */
    public static function make(
        bool $startHidden = false,
        bool $allDay = false,
        bool $shiftScheduleTimezone = false,
        bool $relationship = true,
    ): Section {
        if (! $startHidden) {
            $start = DateTimePicker::make('start')
                ->timezone(UserSettingsService::timezone())
                ->live()
                ->default(now()->addHour()->startOfHour())
                ->required()
                ->columnSpanFull()
                ->helperText('Set a time the schedule should start.');
        } else {
            $start = Hidden::make('start')
                ->default(now()->addHour()->startOfHour());
        }

        $section = $relationship
            ? Section::make()->relationship('schedule')
            : Section::make()->statePath('schedule');

        return $section
            ->columnSpanFull()
            ->schema([
                $start,
                Hidden::make('duration')
                    ->default(1),
                FusedGroup::make([
                    TextInput::make('interval')
                        ->label('Interval')
                        ->prefix('Every')
                        ->numeric()
                        ->minValue(1)
                        ->required()
                        ->rules('gt:0')
                        ->default(1)
                        ->live(onBlur: true),
                    Select::make('frequency')
                        ->label('Frequency')
                        ->options(fn (Get $get): array => static::frequencyOptions($get->integer('interval')))
                        ->enum(ScheduleFrequency::class)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->default(ScheduleFrequency::WEEKLY)
                        ->live(),
                ])
                    ->label('Repeats')
                    ->helperText('How often it repeats.')
                    ->columns(2),
                ToggleButtons::make('by_day')
                    ->label('On')
                    ->helperText('The days of the week it repeats on.')
                    ->options(static::WEEKDAYS)
                    ->multiple()
                    ->grouped()
                    ->default(fn (): array => [Str::of(today()->format('D'))->substr(0, 2)->upper()->toString()])
                    ->required(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::WEEKLY)
                    ->visible(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::WEEKLY)
                    ->live(),
                Select::make('by_month_day')
                    ->label('On Day')
                    ->helperText('The days of the month it repeats on.')
                    ->placeholder('The same day as the start')
                    ->options(static::monthDays())
                    ->multiple()
                    ->required(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::MONTHLY)
                    ->visible(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::MONTHLY)
                    ->live(),
                Select::make('by_month')
                    ->label('In')
                    ->helperText('The months of the year it repeats in. Leave empty to use the start month.')
                    ->placeholder('The same month as the start')
                    ->options(static::MONTHS)
                    ->multiple()
                    ->visible(fn (Get $get): bool => static::frequency($get) === ScheduleFrequency::YEARLY)
                    ->live(),
                FusedGroup::make([
                    Select::make('end_type')
                        ->label('Ends')
                        ->options(ScheduleEndType::class)
                        ->selectablePlaceholder(false)
                        ->default(ScheduleEndType::NEVER)
                        ->live(),
                    TextInput::make('count')
                        ->label('Occurrences')
                        ->suffix('occurrences')
                        ->numeric()
                        ->minValue(1)
                        ->default(1)
                        ->visible(fn (Get $get): bool => static::endType($get) === ScheduleEndType::AFTER)
                        ->required(fn (Get $get): bool => static::endType($get) === ScheduleEndType::AFTER)
                        ->live(onBlur: true),
                    DatePicker::make('until')
                        ->label('End Date')
                        ->default(today()->addMonth())
                        ->visible(fn (Get $get): bool => static::endType($get) === ScheduleEndType::ON)
                        ->required(fn (Get $get): bool => static::endType($get) === ScheduleEndType::ON)
                        ->dehydrateStateUsing(
                            fn (DateTimeInterface|WeekDay|Month|string|int|float|null $state, Get $get): Carbon => Date::parse($state)
                                ->setTimeFrom(Date::parse($get('start'))),
                        )
                        ->live(),
                ])
                    ->label('Ends')
                    ->helperText('When it stops repeating.')
                    ->columns(fn (Get $get): int => static::endType($get) === ScheduleEndType::NEVER ? 1 : 2),
                TextEntry::make('schedule')
                    ->label('Summary')
                    ->columnSpanFull()
                    ->getStateUsing(
                        fn (Get $get): string => ScheduleService::getSchedulePattern(
                            static::preview($get, $shiftScheduleTimezone),
                            $allDay,
                        ) ?? 'Choose how it repeats to see a summary.',
                    ),
                TextEntry::make('upcoming')
                    ->label('Next Dates')
                    ->columnSpanFull()
                    ->badge()
                    ->color('gray')
                    ->placeholder('None')
                    ->getStateUsing(
                        fn (Get $get): array => static::upcoming(static::preview($get, $shiftScheduleTimezone), $allDay),
                    ),
            ]);
    }

    /**
     * Label each frequency to agree with the interval beside it.
     *
     * @return array<string, string>
     */
    protected static function frequencyOptions(int $interval): array
    {
        return collect([
            ScheduleFrequency::DAILY->value => 'day',
            ScheduleFrequency::WEEKLY->value => 'week',
            ScheduleFrequency::MONTHLY->value => 'month',
            ScheduleFrequency::YEARLY->value => 'year',
        ])
            ->map(fn (string $unit): string => Str::plural($unit, max($interval, 1)))
            ->all();
    }

    /**
     * Get the days of a month keyed by their number.
     *
     * @return array<int, string>
     */
    protected static function monthDays(): array
    {
        return collect(range(1, 31))
            ->mapWithKeys(fn (int $day): array => [$day => Number::ordinal($day)])
            ->all();
    }

    /**
     * Build an unsaved schedule from the form's current state.
     */
    protected static function preview(Get $get, bool $shiftScheduleTimezone): ScheduleModel
    {
        $start = Date::parse($get('start'));

        if ($shiftScheduleTimezone) {
            $start->shiftTimezone(UserSettingsService::timezone())->setTimezone(config('app.timezone'));
        }

        return new ScheduleModel([
            'start' => $start,
            'frequency' => $get('frequency'),
            'interval' => $get('interval'),
            'end_type' => $get('end_type'),
            'count' => $get('count'),
            'until' => $get('until'),
            'by_day' => $get('by_day'),
            'by_month_day' => $get('by_month_day'),
            'by_month' => $get('by_month'),
        ]);
    }

    /**
     * Get the next few dates the schedule lands on, formatted for display.
     *
     * @return list<string>
     */
    protected static function upcoming(ScheduleModel $schedule, bool $allDay, int $limit = 4): array
    {
        $rule = rescue(fn (): ?RRule => ScheduleService::generateRecurringRule($schedule), report: false);

        if (! $rule instanceof RRule) {
            return [];
        }

        return collect($rule->getOccurrencesAfter(now(), true, $limit))
            ->map(fn (DateTimeInterface $date): string => Date::instance($date)
                ->setTimezone(UserSettingsService::timezone())
                ->format($allDay ? 'D, M j, Y' : 'D, M j, Y g:i A'))
            ->values()
            ->all();
    }

    protected static function frequency(Get $get): ?ScheduleFrequency
    {
        /** @var ?ScheduleFrequency $frequency */
        $frequency = $get->enum('frequency', ScheduleFrequency::class, isNullable: true);

        return $frequency;
    }

    protected static function endType(Get $get): ?ScheduleEndType
    {
        /** @var ?ScheduleEndType $endType */
        $endType = $get->enum('end_type', ScheduleEndType::class, isNullable: true);

        return $endType;
    }
}
