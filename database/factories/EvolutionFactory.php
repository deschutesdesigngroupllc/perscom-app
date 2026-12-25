<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Evolution>
 */
class EvolutionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory()->state(['all_day' => false, 'url' => null]),
            'objective' => $this->faker->sentence(),
            'report_mode' => EvolutionReportMode::PER_UNIT,
            'record_type' => EvolutionRecordType::NONE,
        ];
    }

    /**
     * Schedule the evolution from the given catalog entry.
     */
    public function fromCatalog(EvolutionCatalog $entry): static
    {
        return $this->state(fn (): array => [
            'evolution_catalog_id' => $entry->getKey(),
            'objective' => $entry->objective,
            'record_type' => $entry->record_type,
            'record_text' => $entry->record_text,
        ]);
    }

    /**
     * Have the evolution need no After-Action Report.
     */
    public function withoutReport(): static
    {
        return $this->state(fn (): array => ['report_mode' => EvolutionReportMode::NONE]);
    }

    /**
     * Name the given units as taking part in the evolution.
     */
    public function forUnits(Unit ...$units): static
    {
        return $this->hasAttached(collect($units), relationship: 'units');
    }
}
