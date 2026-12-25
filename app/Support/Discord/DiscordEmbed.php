<?php

declare(strict_types=1);

namespace App\Support\Discord;

use App\Pipes\ConvertHtmlToMarkdown;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Pipeline;
use Illuminate\Support\Str;

use function count;
use function is_scalar;
use function is_string;

final class DiscordEmbed
{
    /**
     * The longest Discord allows all of an embed's text to be together.
     */
    public const int TOTAL_LIMIT = 6000;

    public const int TITLE_LIMIT = 256;

    public const int DESCRIPTION_LIMIT = 4096;

    public const int FIELD_NAME_LIMIT = 256;

    public const int FIELD_VALUE_LIMIT = 1024;

    public const int FIELD_COUNT_LIMIT = 25;

    public const int AUTHOR_NAME_LIMIT = 256;

    public const int FOOTER_TEXT_LIMIT = 2048;

    private ?string $title = null;

    private ?string $description = null;

    private ?string $url = null;

    private ?int $color = null;

    private ?string $timestamp = null;

    private ?string $thumbnail = null;

    private ?string $image = null;

    /**
     * @var array{name: string, url?: string, icon_url?: string}|null
     */
    private ?array $author = null;

    /**
     * @var array{text: string, icon_url?: string}|null
     */
    private ?array $footer = null;

    /**
     * @var array<int, array{name: string, value: string, inline: bool}>
     */
    private array $fields = [];

    public static function make(): static
    {
        return new self;
    }

    /**
     * Discord rejects the whole message when an embed URL is not absolute or contains characters such
     * as spaces, so storage paths are made absolute, unsafe characters are encoded, and anything else
     * unusable is dropped.
     */
    public static function absoluteUrl(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        $url = Str::startsWith($url, '/') ? url($url) : $url;

        if (Str::doesntStartWith($url, ['https://', 'http://'])) {
            return null;
        }

        return (string) preg_replace_callback(
            "/[^A-Za-z0-9\\-._~:\\/?#\\[\\]@!$&'()*+,;=%]/",
            fn (array $matches): string => rawurlencode($matches[0]),
            $url,
        );
    }

    /**
     * Convert an organization's HTML into the markdown Discord shows.
     */
    public static function markdown(?string $html): string
    {
        return filled($html)
            ? (string) Pipeline::send($html)->through([ConvertHtmlToMarkdown::class])->thenReturn()
            : '';
    }

    /**
     * Discord cannot display SVG images, so they are left out rather than shown broken.
     */
    public static function imageUrl(?string $url): ?string
    {
        $url = self::absoluteUrl($url);

        $path = Str::lower((string) parse_url((string) $url, PHP_URL_PATH));

        return filled($url) && Str::doesntEndWith($path, '.svg') ? $url : null;
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function url(?string $url): static
    {
        $this->url = self::absoluteUrl($url);

        return $this;
    }

    /**
     * Accepts either an integer color or a hex string such as "#3b82f6".
     */
    public function color(int|string|null $color): static
    {
        $this->color = is_string($color)
            ? (int) hexdec(mb_ltrim($color, '#'))
            : $color;

        return $this;
    }

    public function timestamp(CarbonInterface|string|null $timestamp): static
    {
        $this->timestamp = $timestamp instanceof CarbonInterface
            ? $timestamp->toIso8601String()
            : $timestamp;

        return $this;
    }

    public function thumbnail(?string $url): static
    {
        $this->thumbnail = self::imageUrl($url);

        return $this;
    }

    public function image(?string $url): static
    {
        $this->image = self::imageUrl($url);

        return $this;
    }

    public function author(?string $name, ?string $url = null, ?string $iconUrl = null): static
    {
        $this->author = blank($name) ? null : collect([
            'name' => Str::limit($name, self::AUTHOR_NAME_LIMIT - 3),
            'url' => self::absoluteUrl($url),
            'icon_url' => self::imageUrl($iconUrl),
        ])->filter(filled(...))->all();

        return $this;
    }

    public function footer(?string $text, ?string $iconUrl = null): static
    {
        $this->footer = blank($text) ? null : collect([
            'text' => Str::limit($text, self::FOOTER_TEXT_LIMIT - 3),
            'icon_url' => self::imageUrl($iconUrl),
        ])->filter(filled(...))->all();

        return $this;
    }

    /**
     * Fields with a blank name or value are skipped, as Discord rejects them.
     */
    public function field(?string $name, mixed $value, bool $inline = true): static
    {
        $value = is_scalar($value) ? (string) $value : null;

        if (blank($name) || blank($value) || count($this->fields) >= self::FIELD_COUNT_LIMIT) {
            return $this;
        }

        $this->fields[] = [
            'name' => Str::limit($name, self::FIELD_NAME_LIMIT - 3),
            'value' => Str::limit($value, self::FIELD_VALUE_LIMIT - 3),
            'inline' => $inline,
        ];

        return $this;
    }

    /**
     * Build the embed's payload, kept within Discord's limits.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $embed = collect([
            'title' => filled($this->title) ? Str::limit($this->title, self::TITLE_LIMIT - 3) : null,
            'description' => filled($this->description) ? Str::limit($this->description, self::DESCRIPTION_LIMIT - 3) : null,
            'url' => $this->url,
            'color' => $this->color,
            'timestamp' => $this->timestamp,
            'thumbnail' => filled($this->thumbnail) ? ['url' => $this->thumbnail] : null,
            'image' => filled($this->image) ? ['url' => $this->image] : null,
            'author' => $this->author,
            'footer' => $this->footer,
        ]);

        $used = collect(['title', 'description', 'author.name', 'footer.text'])
            ->sum(fn (string $key): int => Str::length((string) data_get($embed, $key)));

        return $embed
            ->put('fields', $this->fieldsWithin(self::TOTAL_LIMIT - $used))
            ->filter(filled(...))
            ->all();
    }

    /**
     * Shorten or drop the later fields that do not fit in the given length.
     *
     * @return array<int, array{name: string, value: string, inline: bool}>
     */
    private function fieldsWithin(int $length): array
    {
        return collect($this->fields)
            ->map(function (array $field) use (&$length): ?array {
                $room = $length - Str::length($field['name']);

                if ($room <= 3) {
                    return null;
                }

                $value = Str::length($field['value']) > $room
                    ? Str::substr($field['value'], 0, $room - 3).'...'
                    : $field['value'];

                $length = $room - Str::length($value);

                return [...$field, 'value' => $value];
            })
            ->filter()
            ->values()
            ->all();
    }
}
