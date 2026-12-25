<?php

declare(strict_types=1);

namespace App\Filament\App\Resources;

use App\Filament\App\Resources\SubmissionResource\Pages\CreateSubmission;
use App\Filament\App\Resources\SubmissionResource\Pages\EditSubmission;
use App\Filament\App\Resources\SubmissionResource\Pages\ListSubmissions;
use App\Filament\App\Resources\SubmissionResource\Pages\ViewSubmission;
use App\Filament\App\Resources\SubmissionResource\RelationManagers\CommentsRelationManager;
use App\Filament\App\Resources\SubmissionResource\RelationManagers\StatusesRelationManager;
use App\Filament\Exports\SubmissionExporter;
use App\Filament\Forms\Components\MemberSelect;
use App\Models\Form;
use App\Models\Status;
use App\Models\Submission;
use App\Support\Brand;
use App\Traits\Filament\BuildsCustomFieldComponents;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

use function sprintf;

class SubmissionResource extends BaseResource
{
    use BuildsCustomFieldComponents;

    protected static ?string $model = Submission::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderPlus;

    protected static string|UnitEnum|null $navigationGroup = 'Records';

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationParentItem = 'Forms';

    public static function getNavigationBadge(): ?string
    {
        $count = Submission::query()
            ->unread()
            ->count();

        return $count > 0
            ? (string) $count
            : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->columnSpanFull()
                    ->persistTabInQueryString('submission-tab')
                    ->tabs([
                        Tab::make('Submission')
                            ->badge(fn (?Submission $record): ?string => $record->status->name ?? null)
                            ->badgeColor(fn (?Submission $record): array => Color::generateV3Palette($record->status->color ?? Brand::NEUTRAL_HEX))
                            ->icon(Heroicon::OutlinedFolderPlus)
                            ->schema([
                                Select::make('form_id')
                                    ->live()
                                    ->preload()
                                    ->relationship(name: 'form', titleAttribute: 'name')
                                    ->searchable()
                                    ->createOptionForm(fn (Schema $form): Schema => FormResource::form($form)),
                                MemberSelect::make('user_id')
                                    ->relationship(name: 'user', titleAttribute: 'name')
                                    ->searchable(),
                            ]),
                    ]),
                Tabs::make()
                    ->columnSpanFull()
                    ->persistTabInQueryString('form-tab')
                    ->tabs([
                        Tab::make('')
                            ->icon(Heroicon::OutlinedPencilSquare)
                            ->label(fn (Get $get): string => Form::find($get('form_id'))->name ?? 'Form')
                            ->schema(fn (Get $get): array => SubmissionResource::buildCustomFieldInputs(collect(Form::find($get('form_id'))?->fields))),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->persistTabInQueryString('submission-tab')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Submission')
                            ->badge(fn (?Submission $record): ?string => $record->status->name ?? null)
                            ->badgeColor(fn (?Submission $record): array => Color::generateV3Palette($record->status->color ?? Brand::NEUTRAL_HEX))
                            ->icon(Heroicon::OutlinedFolderPlus)
                            ->schema([
                                TextEntry::make('user.display_name')
                                    ->label('Member'),
                                TextEntry::make('form.name')
                                    ->label('Form'),
                                TextEntry::make('discord_sender_name')
                                    ->label('Discord Username')
                                    ->visible(fn (Submission $record): bool => filled($record->discord_sender_name)),
                            ]),
                        Tab::make('Details')
                            ->icon(Heroicon::OutlinedInformationCircle)
                            ->schema([
                                TextEntry::make('read_at')
                                    ->dateTime()
                                    ->label('Read'),
                                TextEntry::make('created_at'),
                                TextEntry::make('updated_at'),
                            ]),
                    ]),
                Tabs::make()
                    ->columnSpanFull()
                    ->persistTabInQueryString('form-tab')
                    ->tabs([
                        Tab::make('')
                            ->icon(Heroicon::OutlinedPencilSquare)
                            ->label(fn (Submission $record): string => $record->form->name ?? 'Form')
                            ->schema(fn (Submission $record): array => SubmissionResource::buildCustomFieldEntries($record->form->fields)),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->emptyStateIcon(Heroicon::OutlinedFolderPlus)
            ->emptyStateDescription('Form responses from members appear here as they come in.')
            ->columns([
                TextColumn::make('form.name')
                    ->weight(fn (Submission $record): ?FontWeight => $record->read_at ? null : FontWeight::Bold)
                    ->icon(fn (Submission $record): ?Heroicon => $record->read_at ? null : Heroicon::OutlinedPlus)
                    ->iconPosition(IconPosition::Before)
                    ->searchable(),
                TextColumn::make('user.display_name')
                    ->label('Member')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('user', fn (Builder $q): Builder => $q->where('name', 'like', sprintf('%%%s%%', $search)))),
                TextColumn::make('status.name')
                    ->placeholder('No Status')
                    ->badge()
                    ->color(fn (?Submission $record): array => Color::generateV3Palette($record->status->color ?? Brand::NEUTRAL_HEX))
                    ->sortable(),
                TextColumn::make('read_at')
                    ->placeholder('Unread')
                    ->label('Read')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->sortable(),
            ])
            ->groups([
                Group::make('form.categoryPivot.category_id')
                    ->label('Category')
                    ->getTitleFromRecordUsing(fn (Submission $record): ?string => $record->form?->categoryPivot?->category?->name),
            ])
            ->filters([
                TernaryFilter::make('read_at')
                    ->label('Read')
                    ->nullable(),
                SelectFilter::make('form')
                    ->relationship('form', 'name')
                    ->preload()
                    ->multiple(),
                SelectFilter::make('status')
                    ->label('Current Status')
                    ->options(fn (): array => Status::query()->orderBy('order')->pluck('name', 'id')->all())
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => blank($data['values'] ?? null) ? $query : $query->whereHas('statuses', fn (Builder $query): Builder => $query
                        ->whereIn('statuses.id', $data['values'])
                        ->whereRaw('model_has_statuses.created_at = (select max(latest.created_at) from model_has_statuses as latest where latest.model_type = model_has_statuses.model_type and latest.model_id = model_has_statuses.model_id)'))),
                SelectFilter::make('user')
                    ->label('Member')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->multiple(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(SubmissionExporter::class)
                    ->icon(Heroicon::OutlinedDocumentArrowDown),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultGroup('form.categoryPivot.category_id');
    }

    public static function getRelations(): array
    {
        return [
            CommentsRelationManager::class,
            StatusesRelationManager::class,
        ];
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSubmissions::route('/'),
            'create' => CreateSubmission::route('/create'),
            'edit' => EditSubmission::route('/{record}/edit'),
            'view' => ViewSubmission::route('/{record}'),
        ];
    }
}
