<?php

declare(strict_types=1);

namespace App\Support\Discord;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class DiscordComponents
{
    public const int PRIMARY = 1;

    public const int SECONDARY = 2;

    public const int SUCCESS = 3;

    public const int DANGER = 4;

    private const int LINK = 5;

    private const int BUTTONS_PER_ROW = 5;

    private const int LABEL_LIMIT = 80;

    /**
     * Build a button that sends its id back when pressed.
     *
     * @return array{type: int, style: int, label: string, custom_id: string}
     */
    public static function button(string $label, string $customId, int $style = self::SECONDARY): array
    {
        return [
            'type' => 2,
            'style' => $style,
            'label' => Str::limit($label, self::LABEL_LIMIT - 3),
            'custom_id' => $customId,
        ];
    }

    /**
     * Build a button that opens a web page.
     *
     * @return array{type: int, style: int, label: string, url: string}
     */
    public static function link(string $label, string $url): array
    {
        return [
            'type' => 2,
            'style' => self::LINK,
            'label' => Str::limit($label, self::LABEL_LIMIT - 3),
            'url' => $url,
        ];
    }

    /**
     * Lay buttons out in the rows Discord requires.
     *
     * @param  array<int, array<string, mixed>>  $buttons
     * @return array<int, array{type: int, components: array<int, array<string, mixed>>}>
     */
    public static function rows(array $buttons): array
    {
        return collect($buttons)
            ->chunk(self::BUTTONS_PER_ROW)
            ->map(fn (Collection $row): array => ['type' => 1, 'components' => $row->values()->all()])
            ->values()
            ->all();
    }
}
