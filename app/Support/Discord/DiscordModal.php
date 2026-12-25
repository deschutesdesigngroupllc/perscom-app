<?php

declare(strict_types=1);

namespace App\Support\Discord;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class DiscordModal
{
    /**
     * Discord's limits for a pop-up form.
     */
    public const int INPUT_LIMIT = 5;

    public const int LABEL_LIMIT = 45;

    public const int OPTION_LIMIT = 25;

    public const int OPTION_LENGTH_LIMIT = 100;

    private const int TEXT_LIMIT = 4000;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $inputs = [];

    private function __construct(private readonly string $customId, private readonly string $title) {}

    public static function make(string $customId, string $title): self
    {
        return new self($customId, $title);
    }

    /**
     * Read the answers out of a submitted pop-up, keyed by input id.
     *
     * @param  array<string, mixed>  $payload
     * @return Collection<string, string|null>
     */
    public static function answers(array $payload): Collection
    {
        return collect((array) data_get($payload, 'data.components'))
            ->map(fn (mixed $label): mixed => data_get($label, 'component'))
            ->filter()
            ->mapWithKeys(function (array $input): array {
                $answer = data_get($input, 'value') ?? data_get($input, 'values.0');

                return [(string) data_get($input, 'custom_id') => blank($answer) ? null : (string) $answer];
            });
    }

    public function text(
        string $id,
        string $label,
        bool $required = false,
        bool $multiline = false,
        ?string $help = null,
        ?string $placeholder = null,
    ): self {
        return $this->input($label, $help, collect([
            'type' => 4,
            'custom_id' => $id,
            'style' => $multiline ? 2 : 1,
            'max_length' => self::TEXT_LIMIT,
            'placeholder' => filled($placeholder) ? Str::limit($placeholder, 97) : null,
        ])->filter()->put('required', $required)->all());
    }

    /**
     * Add a question answered by picking one option.
     *
     * @param  array<array-key, mixed>  $options  labels keyed by value
     */
    public function select(
        string $id,
        string $label,
        array $options,
        bool $required = false,
        ?string $help = null,
    ): self {
        return $this->input($label, $help, [
            'type' => 3,
            'custom_id' => $id,
            'required' => $required,
            'min_values' => $required ? 1 : 0,
            'max_values' => 1,
            'options' => collect($options)
                ->map(
                    fn (mixed $option, int|string $value): array => [
                        'label' => (string) $option,
                        'value' => (string) $value,
                    ],
                )
                ->values()
                ->all(),
        ]);
    }

    /**
     * Build the pop-up's payload.
     *
     * @return array{custom_id: string, title: string, components: array<int, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'custom_id' => $this->customId,
            'title' => Str::limit($this->title, 42),
            'components' => $this->inputs,
        ];
    }

    /**
     * Add an input under its label and help text.
     *
     * @param  array<string, mixed>  $component
     */
    private function input(string $label, ?string $help, array $component): self
    {
        $this->inputs[] = collect([
            'type' => 18,
            'label' => $label,
            'description' => filled($help) ? Str::of($help)->stripTags()->limit(97)->value() : null,
            'component' => $component,
        ])->filter()->all();

        return $this;
    }
}
