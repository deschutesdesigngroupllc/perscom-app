<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\EvolutionCatalogs\Schemas;

use App\Models\Enums\EvolutionRecordType;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class EvolutionCatalogForm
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
                            ->icon(Heroicon::OutlinedRectangleStack)
                            ->schema([
                                TextInput::make('name')
                                    ->helperText('The name of the evolution.')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('default_duration_minutes')
                                    ->label('Default Duration')
                                    ->helperText('How long the evolution usually runs.')
                                    ->placeholder('No default')
                                    ->suffix('minutes')
                                    ->nullable()
                                    ->integer()
                                    ->minValue(1),
                                Textarea::make('objective')
                                    ->helperText('What the evolution sets out to achieve.')
                                    ->nullable()
                                    ->rows(3)
                                    ->maxLength(65535)
                                    ->columnSpanFull(),
                                RichEditor::make('description')
                                    ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                                    ->helperText('A brief description of the evolution.')
                                    ->nullable()
                                    ->maxLength(65535)
                                    ->columnSpanFull(),
                            ])
                            ->columns(),
                        Tab::make('Record')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->schema([
                                ToggleButtons::make('record_type')
                                    ->label('Record Produced')
                                    ->helperText('The record members marked Present receive.')
                                    ->options(EvolutionRecordType::class)
                                    ->default(EvolutionRecordType::NONE)
                                    ->inline()
                                    ->required()
                                    ->live(),
                                RichEditor::make('record_text')
                                    ->label('Default Record Text')
                                    ->extraInputAttributes(['style' => 'min-height: 10rem;'])
                                    ->helperText('The text each record starts with.')
                                    ->nullable()
                                    ->maxLength(65535)
                                    ->visible(fn (Get $get): bool => static::producesRecord($get)),
                                Select::make('competencies')
                                    ->helperText('The competencies the evolution grants.')
                                    ->relationship(name: 'competencies', titleAttribute: 'name')
                                    ->preload()
                                    ->multiple()
                                    ->searchable(),
                                Select::make('credentials')
                                    ->helperText('The credentials the evolution grants.')
                                    ->relationship(name: 'credentials', titleAttribute: 'name')
                                    ->preload()
                                    ->multiple()
                                    ->searchable(),
                            ]),
                    ]),
            ]);
    }

    protected static function producesRecord(Get $get): bool
    {
        $type = $get->enum('record_type', EvolutionRecordType::class, isNullable: true);

        return $type instanceof EvolutionRecordType && $type !== EvolutionRecordType::NONE;
    }
}
