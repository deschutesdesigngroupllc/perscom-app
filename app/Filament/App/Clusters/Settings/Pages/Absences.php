<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\Settings\Pages;

use App\Filament\App\Clusters\Settings;
use App\Models\Status;
use App\Settings\AbsenceSettings;
use BackedEnum;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class Absences extends SettingsPage
{
    protected static ?string $cluster = Settings::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserMinus;

    protected static ?string $navigationLabel = 'Absences';

    protected static string|UnitEnum|null $navigationGroup = 'Users';

    protected static string $settings = AbsenceSettings::class;

    protected ?string $subheading = 'Choose what happens when a member is marked Absent from an evolution.';

    protected static ?int $navigationSort = 22;

    protected static ?string $slug = 'users/absences';

    public static function canAccess(): bool
    {
        return parent::canAccess()
            && Auth::user()->hasRole(Utils::getSuperAdminName())
            && ! App::isDemo();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Settings')
                            ->icon(Heroicon::OutlinedCog)
                            ->schema([
                                Toggle::make('notify_absent_member')
                                    ->label('Notify Absent Members')
                                    ->helperText(
                                        'Tell a member each time they are marked Absent on an After-Action Report.',
                                    ),
                                TextInput::make('consecutive_absence_threshold')
                                    ->label('Consecutive Absences')
                                    ->helperText(
                                        'The number of unexcused absences in a row that is followed up, '
                                        .'or empty to turn follow-up off.',
                                    )
                                    ->placeholder('Off')
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(100)
                                    ->live(onBlur: true)
                                    ->dehydrateStateUsing(
                                        fn (mixed $state): ?int => filled($state) ? (int) $state : null,
                                    ),
                                Toggle::make('notify_leadership')
                                    ->label('Notify Leadership')
                                    ->helperText('Tell the leaders of a member\'s unit when the member reaches it.')
                                    ->visible(fn (Get $get): bool => $get->filled('consecutive_absence_threshold')),
                                Select::make('status_id')
                                    ->label('Status')
                                    ->helperText(
                                        'The status given to a member who reaches it, kept in their status history.',
                                    )
                                    ->placeholder('None')
                                    ->options(fn (): array => Status::query()
                                        ->orderBy('order')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->searchable()
                                    ->visible(fn (Get $get): bool => $get->filled('consecutive_absence_threshold')),
                            ]),
                    ]),
            ]);
    }
}
