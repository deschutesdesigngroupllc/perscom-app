<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Schemas;

use App\Models\AbsenceEscalation;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportAmendment;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\AfterActionReportStatus;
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
                                        TableColumn::make('Follow-Up'),
                                    ])
                                    ->schema([
                                        TextEntry::make('user.name')
                                            ->placeholder('Unknown'),
                                        TextEntry::make('state')
                                            ->badge()
                                            ->placeholder('Not marked'),
                                        TextEntry::make('follow_up')
                                            ->state(fn (AfterActionReportRoll $record): ?string => static::followUp(
                                                $record,
                                            ))
                                            ->badge()
                                            ->color('danger')
                                            ->placeholder('None'),
                                    ]),
                                TextEntry::make('totals')
                                    ->state(fn (AfterActionReport $record): string => static::totals($record)),
                            ]),
                        Tab::make('Review')
                            ->icon(Heroicon::OutlinedCheckBadge)
                            ->columns()
                            ->visible(fn (AfterActionReport $record): bool => static::isReviewed($record)
                                || static::isReturned($record))
                            ->schema([
                                TextEntry::make('reviewedBy.name')
                                    ->placeholder('None')
                                    ->visible(fn (AfterActionReport $record): bool => static::isReviewed($record)),
                                TextEntry::make('reviewed_at')
                                    ->dateTime()
                                    ->placeholder('None')
                                    ->visible(fn (AfterActionReport $record): bool => static::isReviewed($record)),
                                TextEntry::make('returnedBy.name')
                                    ->placeholder('None')
                                    ->visible(fn (AfterActionReport $record): bool => static::isReturned($record)),
                                TextEntry::make('returned_at')
                                    ->dateTime()
                                    ->placeholder('None')
                                    ->visible(fn (AfterActionReport $record): bool => static::isReturned($record)),
                                TextEntry::make('review_comment')
                                    ->label(fn (AfterActionReport $record): string => static::isReturned($record)
                                        ? 'Reason'
                                        : 'Comment')
                                    ->placeholder('None')
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Amendments')
                            ->icon(Heroicon::OutlinedPencilSquare)
                            ->visible(fn (AfterActionReport $record): bool => ! $record->isDraft())
                            ->schema([
                                RepeatableEntry::make('amendments')
                                    ->hiddenLabel()
                                    ->placeholder('This report has not been amended')
                                    ->table([
                                        TableColumn::make('Amended By'),
                                        TableColumn::make('Amended At'),
                                        TableColumn::make('Changes'),
                                    ])
                                    ->schema([
                                        TextEntry::make('user.name')
                                            ->placeholder('Unknown'),
                                        TextEntry::make('created_at')
                                            ->dateTime(),
                                        TextEntry::make('changes')
                                            ->state(fn (AfterActionReportAmendment $record): array => $record
                                                ->describe())
                                            ->listWithLineBreaks(),
                                    ]),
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

    protected static function isReviewed(AfterActionReport $record): bool
    {
        return $record->status === AfterActionReportStatus::REVIEWED;
    }

    protected static function isReturned(AfterActionReport $record): bool
    {
        return $record->status === AfterActionReportStatus::RETURNED;
    }

    /**
     * Say how many absences in a row the entry escalated at, if it did.
     */
    protected static function followUp(AfterActionReportRoll $entry): ?string
    {
        if ($entry->state !== RollState::ABSENT) {
            return null;
        }

        $count = AbsenceEscalation::query()
            ->where('after_action_report_id', $entry->after_action_report_id)
            ->where('user_id', $entry->user_id)
            ->value('consecutive_absences');

        return filled($count) ? sprintf('%d Consecutive Absences', $count) : null;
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
