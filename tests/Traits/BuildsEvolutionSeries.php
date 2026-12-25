<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Data\Events\OccurrenceData;
use App\Models\Event;
use App\Models\EventOccurrence;
use App\Models\Evolution;
use App\Models\EvolutionSeries;
use App\Models\Unit;
use App\Services\EventOccurrenceService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

trait BuildsEvolutionSeries
{
    use MakesRegistrationEvents;

    /**
     * Build a weekly drill night with a series plan.
     *
     * It repeats every Monday from January 4, 2027.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function makeSeries(array $attributes = [], Unit ...$units): EvolutionSeries
    {
        $event = $this->makeWeeklyEvent(Date::parse('2027-01-04 20:00:00'));

        return EvolutionSeries::factory()->forUnits(...$units)->createQuietly([
            'event_id' => $event->getKey(),
            ...$attributes,
        ]);
    }

    /**
     * Store the date of the repeating event that starts at the given time.
     */
    protected function storeOccurrence(Event $event, CarbonInterface|string $starts): EventOccurrence
    {
        $occurrence = EventOccurrenceService::find($event, Date::parse($starts));

        $this->assertInstanceOf(OccurrenceData::class, $occurrence);

        return EventOccurrenceService::persist($occurrence);
    }

    /**
     * Get the evolution made for the date that starts at the given time.
     */
    protected function evolutionOn(Event $event, string $starts): ?Evolution
    {
        return Evolution::query()
            ->where('event_id', $event->getKey())
            ->whereRelation('occurrence', 'starts', Date::parse($starts))
            ->first();
    }
}
