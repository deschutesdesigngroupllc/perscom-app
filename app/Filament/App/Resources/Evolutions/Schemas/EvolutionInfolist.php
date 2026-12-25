<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Evolutions\Schemas;

use App\Filament\App\Resources\EventResource;
use App\Models\Evolution;
use App\Services\EvolutionService;
use App\Services\UserSettingsService;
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
                                    ->url(fn (Evolution $record): string => EventResource::getUrl('view', [
                                        'record' => $record->event_id,
                                    ])),
                                TextEntry::make('event.calendar.name')
                                    ->label('Calendar')
                                    ->placeholder('None'),
                                TextEntry::make('event.starts')
                                    ->label('Starts')
                                    ->dateTime('M j, Y g:i A')
                                    ->timezone(fn (): string => UserSettingsService::timezone()),
                                TextEntry::make('event.ends')
                                    ->label('Ends')
                                    ->dateTime('M j, Y g:i A')
                                    ->timezone(fn (): string => UserSettingsService::timezone()),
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
                                TextEntry::make('record_text')
                                    ->placeholder('None')
                                    ->html()
                                    ->prose(),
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
}
