<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enums\EvolutionRecordType;
use App\Models\EvolutionCatalog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EvolutionCatalog>
 */
class EvolutionCatalogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->words(3, true),
            'description' => $this->faker->paragraph(),
            'objective' => $this->faker->sentence(),
            'default_duration_minutes' => $this->faker->randomElement([60, 90, 120, 180]),
            'record_type' => EvolutionRecordType::NONE,
        ];
    }

    /**
     * Have the entry produce the given record, with default record text.
     */
    public function producing(EvolutionRecordType $type): static
    {
        return $this->state(fn (): array => [
            'record_type' => $type,
            'record_text' => $this->faker->sentence(),
        ]);
    }
}
