<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Schemas;

use App\Models\Enums\RollState;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Arr;

use function in_array;
use function sprintf;

class AfterActionReportForm
{
    /**
     * Get the fields for the sections a report is written in.
     *
     * @return array<int, Textarea>
     */
    public static function sections(): array
    {
        return [
            Textarea::make('objective')
                ->helperText('What the evolution set out to achieve.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
            Textarea::make('summary')
                ->helperText('What happened, in the order it happened.')
                ->nullable()
                ->rows(5)
                ->maxLength(65535),
            Textarea::make('sustain')
                ->helperText('What went well and should be repeated.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
            Textarea::make('improve')
                ->helperText('What should change next time.')
                ->nullable()
                ->rows(3)
                ->maxLength(65535),
        ];
    }

    /**
     * Get the roll, one row per member with the state they are marked.
     *
     * A submitted report keeps every member marked, so its roll requires a state.
     */
    public static function roll(bool $submitted = false): Repeater
    {
        return Repeater::make('roll')
            ->helperText($submitted
                ? 'Attendance and records follow the roll when you save.'
                : 'Mark each member Present, Excused, or Absent before submitting.')
            ->table([
                TableColumn::make('Member'),
                TableColumn::make('Status'),
            ])
            ->compact()
            ->schema([
                Hidden::make('expected')
                    ->default(false),
                Select::make('user_id')
                    ->label('Member')
                    ->options(fn (): array => static::memberOptions())
                    ->searchable()
                    ->required()
                    ->distinct()
                    ->disabled(fn (Get $get): bool => $get->boolean('expected'))
                    ->dehydrated(),
                ToggleButtons::make('state')
                    ->label('Status')
                    ->options(RollState::class)
                    ->inline()
                    ->required($submitted),
            ])
            ->addActionLabel('Add Member')
            ->reorderable(false)
            ->deleteAction(fn (Action $action): Action => $action->hidden(
                fn (array $arguments, Repeater $component): bool => (bool) data_get(
                    $component->getRawState(),
                    sprintf('%s.expected', $arguments['item'] ?? ''),
                    false,
                ),
            ))
            ->defaultItems(0);
    }

    /**
     * Build the rows of the roll, ordered by member name.
     *
     * @param  array<int, RollState|null>  $roll  the state of each member, keyed by member
     * @param  array<int, int>  $expectedMemberIds  the members who cannot be taken off the roll
     * @return list<array{user_id: int, state: RollState|null, expected: bool}>
     */
    public static function rollRows(array $roll, array $expectedMemberIds): array
    {
        return User::query()
            ->whereKey(array_keys($roll))
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (int $userId): array => [
                'user_id' => $userId,
                'state' => $roll[$userId] ?? null,
                'expected' => in_array($userId, $expectedMemberIds, true),
            ])
            ->values()
            ->all();
    }

    /**
     * Read the state of each member from the submitted rows, keyed by member.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, RollState|string|null>
     */
    public static function rollFrom(array $data): array
    {
        return collect(Arr::wrap(data_get($data, 'roll', [])))
            ->filter(fn (array $entry): bool => filled($entry['user_id'] ?? null))
            ->mapWithKeys(fn (array $entry): array => [(int) $entry['user_id'] => $entry['state'] ?? null])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    protected static function memberOptions(): array
    {
        return once(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all());
    }
}
