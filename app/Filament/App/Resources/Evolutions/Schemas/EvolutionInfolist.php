<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Schemas;

use App\Filament\App\Resources\EventResource;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\EvolutionSeries;
use App\Services\DerivedRecordService;
use App\Services\EvolutionService;
use App\Services\ScheduleService;
use App\Services\UserSettingsService;
use Carbon\CarbonInterface;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class EvolutionInfolist
{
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
                            ->columns()
                            ->schema([
                                TextEntry::make('event.name')
                                    ->label('Event')
                                    ->icon(Heroicon::OutlinedCalendarDays)
                                    ->url(fn (Evolution $record): string => static::eventUrl($record)),
                                TextEntry::make('event.calendar.name')
                                    ->label('Calendar')
                                    ->placeholder('None'),
                                TextEntry::make('starts')
                                    ->state(fn (Evolution $record): ?CarbonInterface => $record->startsAt())
                                    ->dateTime('M j, Y g:i A')
                                    ->timezone(fn (): string => UserSettingsService::timezone()),
                                TextEntry::make('ends')
                                    ->state(fn (Evolution $record): ?CarbonInterface => $record->endsAt())
                                    ->dateTime('M j, Y g:i A')
                                    ->timezone(fn (): string => UserSettingsService::timezone()),
                                TextEntry::make('cancelled')
                                    ->label('Status')
                                    ->state('Cancelled')
                                    ->helperText('This date was cancelled, so nobody is expected.')
                                    ->badge()
                                    ->color('danger')
                                    ->visible(fn (Evolution $record): bool => $record->isCancelled()),
                                TextEntry::make('event.location')
                                    ->label('Location')
                                    ->placeholder('None'),
                                TextEntry::make('catalogEntry.name')
                                    ->label('Catalog Entry')
                                    ->placeholder('Ad hoc'),
                                TextEntry::make('objective')
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Units')
                            ->icon(Heroicon::OutlinedUserGroup)
                            ->columns()
                            ->schema([
                                TextEntry::make('units.name')
                                    ->label('Participating Units')
                                    ->placeholder('None')
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('expected_members')
                                    ->label('Expected Members')
                                    ->state(fn (Evolution $record): int => EvolutionService::expectedMembers($record)
                                        ->count())
                                    ->numeric(),
                                TextEntry::make('report_mode')
                                    ->label('After-Action Reports')
                                    ->badge()
                                    ->color('gray'),
                            ]),
                        Tab::make('Record')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->schema([
                                TextEntry::make('record_type')
                                    ->label('Record Produced')
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('records_created')
                                    ->helperText('How many members hold a record from this evolution.')
                                    ->state(fn (Evolution $record): int => DerivedRecordService::recordCount($record))
                                    ->numeric(),
                                TextEntry::make('record_text')
                                    ->placeholder('None')
                                    ->html()
                                    ->prose(),
                            ]),
                        Tab::make('Series')
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->columns()
                            ->visible(fn (Evolution $record): bool => static::series($record)
                                instanceof EvolutionSeries)
                            ->schema([
                                TextEntry::make('series_repeats')
                                    ->label('Repeats')
                                    ->state(fn (Evolution $record): ?string => static::repeatPattern($record))
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                                TextEntry::make('series_catalog_entry')
                                    ->label('Catalog Entry')
                                    ->state(fn (Evolution $record): ?string => static::series($record)
                                        ?->catalogEntry
                                        ?->name)
                                    ->placeholder('Ad hoc'),
                                TextEntry::make('series_units')
                                    ->label('Participating Units')
                                    ->state(fn (Evolution $record): array => static::series($record)
                                        ?->units
                                        ->pluck('name')
                                        ->all() ?? [])
                                    ->placeholder('None')
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('series_report_mode')
                                    ->label('After-Action Reports')
                                    ->state(fn (Evolution $record): ?EvolutionReportMode => static::series($record)
                                        ?->report_mode)
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('series_record_type')
                                    ->label('Record Produced')
                                    ->state(fn (Evolution $record): ?EvolutionRecordType => static::series($record)
                                        ?->record_type)
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('series_lookahead_days')
                                    ->label('Schedule Ahead')
                                    ->state(fn (Evolution $record): ?int => static::series($record)?->lookahead_days)
                                    ->suffix(' days')
                                    ->helperText('Changes to the series apply to dates that have no evolution yet.'),
                                TextEntry::make('series_objective')
                                    ->label('Objective')
                                    ->state(fn (Evolution $record): ?string => static::series($record)?->objective)
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Details')
                            ->icon(Heroicon::OutlinedInformationCircle)
                            ->columns()
                            ->schema([
                                TextEntry::make('author.name')
                                    ->label('Scheduled By')
                                    ->placeholder('None'),
                                TextEntry::make('created_at'),
                                TextEntry::make('updated_at'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Get the event page, on the date the evolution was made for.
     */
    public static function eventUrl(Evolution $evolution): string
    {
        return EventResource::getUrl('view', [
            'record' => $evolution->event_id,
            ...(filled($evolution->event_occurrence_id)
                ? ['occurrence' => $evolution->startsAt()?->getTimestamp()]
                : []),
        ]);
    }

    /**
     * Get the plan that makes an evolution for each date of the event.
     */
    public static function series(Evolution $evolution): ?EvolutionSeries
    {
        return $evolution->event?->evolutionSeries;
    }

    protected static function repeatPattern(Evolution $evolution): ?string
    {
        $event = $evolution->event;

        if (! $event instanceof Event || blank($event->schedule)) {
            return null;
        }

        return ScheduleService::getSchedulePattern($event->schedule, $event->all_day);
    }
}
