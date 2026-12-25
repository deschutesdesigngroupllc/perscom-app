<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports;

use App\Filament\App\Resources\AfterActionReports\Pages\ListAfterActionReports;
use App\Filament\App\Resources\AfterActionReports\Pages\ViewAfterActionReport;
use App\Filament\App\Resources\AfterActionReports\Schemas\AfterActionReportInfolist;
use App\Filament\App\Resources\AfterActionReports\Tables\AfterActionReportsTable;
use App\Filament\App\Resources\BaseResource;
use App\Models\AfterActionReport;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use UnitEnum;

use function sprintf;

class AfterActionReportResource extends BaseResource
{
    protected static ?string $model = AfterActionReport::class;

    protected static ?string $modelLabel = 'after-action report';

    protected static ?string $pluralModelLabel = 'after-action reports';

    protected static ?string $slug = 'after-action-reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 40;

    public static function infolist(Schema $schema): Schema
    {
        return AfterActionReportInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AfterActionReportsTable::configure($table);
    }

    /**
     * Get the reports the member may read.
     *
     * @return Builder<AfterActionReport>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<AfterActionReport> $query */
        $query = parent::getEloquentQuery()->with(['evolution.event', 'evolution.occurrence', 'unit', 'author']);

        $user = Auth::user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->can('viewEvery', AfterActionReport::class)) {
            return $query;
        }

        return $query->readableBy($user);
    }

    public static function getTitleCaseModelLabel(): string
    {
        return 'After-Action Report';
    }

    public static function getTitleCasePluralModelLabel(): string
    {
        return 'After-Action Reports';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListAfterActionReports::route('/'),
            'view' => ViewAfterActionReport::route('/{record}'),
        ];
    }

    /**
     * @param  AfterActionReport  $record
     */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof AfterActionReport ? static::title($record) : null;
    }

    /**
     * @param  AfterActionReport  $record
     */
    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return static::title($record);
    }

    /**
     * @param  AfterActionReport  $record
     * @return string[]
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (blank($record->summary)) {
            return [];
        }

        return [
            Str::of($record->summary)->stripTags()->limit()->squish()->toString(),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return [
            'evolution.event.name',
            'unit.name',
            'objective',
            'summary',
            'sustain',
            'improve',
            'author.name',
            'submittedBy.name',
        ];
    }

    /**
     * Name the report after its evolution and the unit it accounts for.
     */
    protected static function title(AfterActionReport $report): string
    {
        return sprintf(
            '%s (%s)',
            $report->evolution->event->name ?? $report->getLabel(),
            $report->unit->name ?? 'Whole Evolution',
        );
    }
}
