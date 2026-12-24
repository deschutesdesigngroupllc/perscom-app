<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use App\Models\Schedule;
use Carbon\CarbonInterface;

trait MakesRegistrationEvents
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeOneTimeEvent(?CarbonInterface $starts = null, array $attributes = []): Event
    {
        $starts ??= now()->addDay();

        return Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => $starts,
            'ends' => $starts->copy()->addHour(),
            'registration_enabled' => true,
            'registration_deadline' => null,
            ...$attributes,
        ]);
    }

    protected function makeWeeklyEvent(CarbonInterface $start): Event
    {
        $event = Event::factory()->createQuietly([
            'all_day' => false,
            'repeats' => true,
            'starts' => $start,
            'ends' => $start->copy()->addHour(),
            'registration_enabled' => true,
            'registration_deadline' => null,
        ]);
        Schedule::factory()->for($event, 'repeatable')->createQuietly([
            'start' => $start,
            'duration' => 1,
            'frequency' => ScheduleFrequency::WEEKLY,
            'interval' => 1,
            'end_type' => ScheduleEndType::NEVER,
        ]);

        return $event->refresh();
    }
}
