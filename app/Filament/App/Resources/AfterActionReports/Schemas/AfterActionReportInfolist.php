<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Schemas;

use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\RollState;
use App\Services\UserSettingsService;
use Carbon\CarbonInterface;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

use function sprintf;

class AfterActionReportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->columnSpanFull()
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Report')
                            ->icon(Heroicon::OutlinedClipboardDocumentList)
                            ->columns()
                            ->schema([
                                TextEntry::make('evolution.event.name')
                                    ->label('Evolution')
                                    ->placeholder('None'),
                                TextEntry::make('unit.name')
                                    ->placeholder('Whole evolution'),
                                TextEntry::make('evolution_starts')
                                    ->label('Date')
                                    ->state(fn (AfterActionReport $record): ?CarbonInterface => $record
                                        ->evolution
                                        ?->startsAt())
                                    ->dateTime('M j, Y g:i A')
                                    ->timezone(fn (): string => UserSettingsService::timezone())
                                    ->placeholder('None'),
                                TextEntry::make('status')
                                    ->badge(),
                                TextEntry::make('objective')
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                                TextEntry::make('summary')
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                                TextEntry::make('sustain')
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                                TextEntry::make('improve')
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Roll')
                            ->icon(Heroicon::OutlinedUserGroup)
                            ->schema([
                                RepeatableEntry::make('roll')
                                    ->hiddenLabel()
                                    ->placeholder('Nobody is on the roll')
                                    ->table([
                                        TableColumn::make('Member'),
                                        TableColumn::make('Status'),
                                    ])
                                    ->schema([
                                        TextEntry::make('user.name')
                                            ->placeholder('Unknown'),
                                        TextEntry::make('state')
                                            ->badge()
                                            ->placeholder('Not marked'),
                                    ]),
                                TextEntry::make('totals')
                                    ->state(fn (AfterActionReport $record): string => static::totals($record)),
                            ]),
                        Tab::make('Details')
                            ->icon(Heroicon::OutlinedInformationCircle)
                            ->columns()
                            ->schema([
                                TextEntry::make('author.name')
                                    ->placeholder('None'),
                                TextEntry::make('submittedBy.name')
                                    ->placeholder('Not submitted'),
                                TextEntry::make('submitted_at')
                                    ->dateTime()
                                    ->placeholder('Not submitted'),
                                TextEntry::make('created_at'),
                                TextEntry::make('updated_at'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Count the members marked in each state of the roll.
     */
    protected static function totals(AfterActionReport $record): string
    {
        return collect(RollState::cases())
            ->map(fn (RollState $state): string => sprintf(
                '%d %s',
                $record->roll->filter(fn (AfterActionReportRoll $entry): bool => $entry->state === $state)->count(),
                $state->getLabel(),
            ))
            ->implode(', ');
    }
}
