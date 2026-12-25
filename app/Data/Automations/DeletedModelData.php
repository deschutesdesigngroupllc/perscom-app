<?php

declare(strict_types=1);

namespace App\Data\Automations;

use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

class DeletedModelData extends Data
{
    /**
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $class,
        public ?string $connection,
        public array $attributes,
    ) {}

    /**
     * Capture a model whose row is gone, so it can cross the queue.
     */
    public static function fromModel(Model $model): self
    {
        return new self($model::class, $model->getConnectionName(), $model->getAttributes());
    }

    /**
     * Rebuild the model as it was when it was deleted.
     */
    public function toModel(): Model
    {
        return (new $this->class)
            ->newInstance()
            ->setConnection($this->connection)
            ->setRawAttributes($this->attributes, true);
    }
}
