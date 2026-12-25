<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Event;
use App\Models\EvolutionSeries;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EvolutionSeries>
 */
class EvolutionSeriesFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory()->withSchedule()->state(['url' => null]),
            'objective' => $this->faker->sentence(),
            'report_mode' => EvolutionReportMode::PER_UNIT,
            'record_type' => EvolutionRecordType::NONE,
            'lookahead_days' => EvolutionSeries::DEFAULT_LOOKAHEAD_DAYS,
        ];
    }

    /**
     * Name the given units as taking part in every evolution of the series.
     */
    public function forUnits(Unit ...$units): static
    {
        return $this->hasAttached(collect($units), relationship: 'units');
    }
}
