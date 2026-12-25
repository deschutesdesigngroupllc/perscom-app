<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Exceptions\EvolutionAuthorityException;
use App\Models\Calendar;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\ScheduleFrequency;
use App\Models\EventRegistration;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\EvolutionSeries;
use App\Models\TrainingRecord;
use App\Notifications\Tenant\EvolutionScheduled;
use App\Services\EventAttendanceService;
use App\Services\EventOccurrenceService;
use App\Services\EvolutionService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;
use Tests\Traits\BuildsEvolutionSeries;

class EvolutionServiceSeriesTest extends TenantTestCase
{
    use BuildsChainOfCommand;
    use BuildsEvolutionSeries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();

        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
    }

    public function test_an_evolution_is_made_for_each_date_inside_the_lookahead_window(): void
    {
        $series = $this->makeSeries();

        $made = EvolutionService::generateForSeries($series);

        $this->assertSame(4, $made);
        $this->assertSame(
            ['2027-01-04 20:00', '2027-01-11 20:00', '2027-01-18 20:00', '2027-01-25 20:00'],
            Evolution::query()
                ->where('event_id', $series->event_id)
                ->orderByStart()
                ->get()
                ->map(fn (Evolution $evolution): ?string => $evolution->startsAt()?->format('Y-m-d H:i'))
                ->all(),
        );
    }

    public function test_each_evolution_copies_the_plan_and_its_units(): void
    {
        $entry = EvolutionCatalog::factory()->createQuietly();
        $author = $this->staff();
        $series = $this->makeSeries([
            'evolution_catalog_id' => $entry->getKey(),
            'author_id' => $author->getKey(),
            'objective' => 'Hold the weekly drill.',
            'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION,
            'record_type' => EvolutionRecordType::TRAINING,
            'record_text' => 'Attended drill.',
        ], $this->company, $this->otherCompany);

        EvolutionService::generateForSeries($series);

        $evolution = $this->evolutionOn($series->event, '2027-01-11 20:00:00');

        $this->assertInstanceOf(Evolution::class, $evolution);
        $this->assertSame($entry->getKey(), $evolution->evolution_catalog_id);
        $this->assertSame($author->getKey(), $evolution->author_id);
        $this->assertSame('Hold the weekly drill.', $evolution->objective);
        $this->assertSame(EvolutionReportMode::WHOLE_EVOLUTION, $evolution->report_mode);
        $this->assertSame(EvolutionRecordType::TRAINING, $evolution->record_type);
        $this->assertSame('Attended drill.', $evolution->record_text);
        $this->assertEqualsCanonicalizing(
            [$this->company->getKey(), $this->otherCompany->getKey()],
            $evolution->units->modelKeys(),
        );
    }

    public function test_running_generation_again_makes_nothing_new(): void
    {
        $series = $this->makeSeries();
        EvolutionService::generateForSeries($series);

        $made = EvolutionService::generateForSeries($series);

        $this->assertSame(0, $made);
        $this->assertSame(4, Evolution::query()->where('event_id', $series->event_id)->count());
    }

    public function test_the_window_moves_forward_with_the_clock(): void
    {
        $series = $this->makeSeries();
        EvolutionService::generateForSeries($series);

        $this->travelTo(Date::parse('2027-01-08 12:00:00'));
        $made = EvolutionService::generateForSeries($series);

        $this->assertSame(1, $made);
        $this->assertInstanceOf(Evolution::class, $this->evolutionOn($series->event, '2027-02-01 20:00:00'));
    }

    public function test_generation_stops_at_the_given_time(): void
    {
        $series = $this->makeSeries();

        $made = EvolutionService::generateForSeries($series, Date::parse('2027-01-12 00:00:00'));

        $this->assertSame(2, $made);
    }

    public function test_a_cancelled_date_gets_no_evolution(): void
    {
        $series = $this->makeSeries();
        $this->storeOccurrence($series->event, '2027-01-11 20:00:00')->update(['cancelled_at' => now()]);

        $made = EvolutionService::generateForSeries($series);

        $this->assertSame(3, $made);
        $this->assertNull($this->evolutionOn($series->event, '2027-01-11 20:00:00'));
    }

    public function test_an_evolution_whose_date_is_cancelled_later_is_kept_and_flagged(): void
    {
        $series = $this->makeSeries([], $this->company);
        $this->member($this->company, $this->rifleman);
        EvolutionService::generateForSeries($series);

        $this->storeOccurrence($series->event, '2027-01-11 20:00:00')->update(['cancelled_at' => now()]);
        EvolutionService::generateForSeries($series);

        $cancelled = $this->evolutionOn($series->event, '2027-01-11 20:00:00');
        $standing = $this->evolutionOn($series->event, '2027-01-18 20:00:00');

        $this->assertTrue($cancelled?->isCancelled());
        $this->assertFalse($standing?->isCancelled());
        $this->assertCount(0, EvolutionService::expectedMembers($cancelled));
        $this->assertCount(1, EvolutionService::expectedMembers($standing));
    }

    public function test_an_evolution_for_a_one_time_event_is_never_cancelled(): void
    {
        $evolution = Evolution::factory()->createQuietly();

        $this->assertFalse($evolution->isCancelled());
    }

    public function test_changing_the_plan_leaves_the_evolutions_already_made(): void
    {
        $series = $this->makeSeries(['objective' => 'Drill.', 'lookahead_days' => 14], $this->company);
        EvolutionService::generateForSeries($series);

        EvolutionService::updateSeries($this->staff(), $series, [
            'objective' => 'Drill with live fire.',
            'report_mode' => EvolutionReportMode::NONE,
            'units' => [$this->otherCompany->getKey()],
            'lookahead_days' => 30,
        ]);

        $made = $this->evolutionOn($series->event, '2027-01-11 20:00:00');
        $future = $this->evolutionOn($series->event, '2027-01-25 20:00:00');

        $this->assertSame('Drill.', $made?->objective);
        $this->assertSame(EvolutionReportMode::PER_UNIT, $made->report_mode);
        $this->assertSame([$this->company->getKey()], $made->units->modelKeys());
        $this->assertSame('Drill with live fire.', $future?->objective);
        $this->assertSame(EvolutionReportMode::NONE, $future->report_mode);
        $this->assertSame([$this->otherCompany->getKey()], $future->units->modelKeys());
    }

    public function test_a_longer_lookahead_makes_the_evolutions_it_now_reaches(): void
    {
        $series = $this->makeSeries(['lookahead_days' => 7]);
        EvolutionService::generateForSeries($series);

        EvolutionService::updateSeries($this->staff(), $series, ['lookahead_days' => 30]);

        $this->assertSame(4, Evolution::query()->where('event_id', $series->event_id)->count());
    }

    public function test_changing_the_plan_refuses_a_unit_outside_the_members_authority(): void
    {
        $series = $this->makeSeries([], $this->company);
        $leader = $this->member($this->company, $this->commander);

        $this->expectException(EvolutionAuthorityException::class);

        EvolutionService::updateSeries($leader, $series, ['units' => [$this->otherCompany->getKey()]]);
    }

    public function test_scheduling_a_series_makes_the_repeating_event_its_plan_and_its_evolutions(): void
    {
        $calendar = Calendar::factory()->createQuietly();
        $starts = Date::parse('2027-01-04 20:00:00');

        $series = EvolutionService::scheduleSeries($this->staff(), [
            'name' => 'Drill Night',
            'calendar_id' => $calendar->getKey(),
            'starts' => $starts,
            'ends' => $starts->copy()->addHours(2),
            'objective' => 'Hold the weekly drill.',
            'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION,
            'units' => [$this->company->getKey()],
            'schedule' => ['frequency' => ScheduleFrequency::WEEKLY, 'interval' => 1],
        ]);

        $event = $series->event;

        $this->assertSame('Drill Night', $event->name);
        $this->assertTrue($event->repeats);
        $this->assertSame(ScheduleFrequency::WEEKLY, $event->schedule->frequency);
        $this->assertSame(2, $event->schedule->duration);
        $this->assertSame('Hold the weekly drill.', $series->objective);
        $this->assertSame(EvolutionReportMode::WHOLE_EVOLUTION, $series->report_mode);
        $this->assertSame([$this->company->getKey()], $series->units->modelKeys());
        $this->assertSame(4, $event->evolutions()->count());
        $this->assertNull($event->evolution);
    }

    public function test_scheduling_a_series_tells_the_expected_members_once(): void
    {
        Notification::fake();
        $member = $this->member($this->platoon, $this->rifleman);
        $starts = Date::parse('2027-01-04 20:00:00');

        $series = EvolutionService::scheduleSeries($this->staff(), [
            'name' => 'Drill Night',
            'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
            'starts' => $starts,
            'units' => [$this->company->getKey()],
        ]);

        Notification::assertSentToTimes($member, EvolutionScheduled::class, 1);
        Notification::assertSentTo($member, fn (EvolutionScheduled $notification): bool => $notification->evolution
            ->is($this->evolutionOn($series->event, '2027-01-04 20:00:00')));
    }

    public function test_generating_evolutions_tells_nobody(): void
    {
        Notification::fake();
        $series = $this->makeSeries([], $this->company);
        $this->member($this->company, $this->rifleman);

        EvolutionService::generateForSeries($series);

        Notification::assertNothingSent();
    }

    public function test_scheduling_a_series_refuses_a_unit_outside_the_members_authority(): void
    {
        $leader = $this->member($this->company, $this->commander);

        $this->expectException(EvolutionAuthorityException::class);

        EvolutionService::scheduleSeries($leader, [
            'name' => 'Drill Night',
            'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
            'starts' => Date::parse('2027-01-04 20:00:00'),
            'units' => [$this->otherCompany->getKey()],
        ]);
    }

    public function test_the_evolution_of_a_date_is_resolved_from_its_occurrence(): void
    {
        $series = $this->makeSeries();
        EvolutionService::generateForSeries($series, Date::parse('2027-01-05 00:00:00'));

        $decorated = EventOccurrenceService::find($series->event, Date::parse('2027-01-04 20:00:00'));
        $plain = EventOccurrenceService::find($series->event, Date::parse('2027-01-11 20:00:00'));

        $this->assertTrue(EvolutionService::forOccurrence($decorated)
            ?->is($this->evolutionOn($series->event, '2027-01-04 20:00:00')));
        $this->assertNull(EvolutionService::forOccurrence($plain));
    }

    public function test_the_evolution_of_a_one_time_event_is_resolved_from_its_only_occurrence(): void
    {
        $evolution = Evolution::factory()->createQuietly();

        $occurrence = EventOccurrenceService::nearest($evolution->event);

        $this->assertTrue(EvolutionService::forOccurrence($occurrence)?->is($evolution));
    }

    public function test_a_date_with_an_evolution_produces_no_training_record_from_attendance(): void
    {
        $series = $this->makeSeries();
        $series->event->update(['creates_training_record' => true]);
        EvolutionService::generateForSeries($series, Date::parse('2027-01-05 00:00:00'));
        $member = $this->member($this->company, $this->rifleman);
        $this->travelTo(Date::parse('2027-01-12 12:00:00'));

        EventAttendanceService::recordAttendance(
            $series->event,
            [$member->getKey()],
            occurrence: EventOccurrenceService::find($series->event, Date::parse('2027-01-04 20:00:00')),
        );
        EventAttendanceService::recordAttendance(
            $series->event,
            [$member->getKey()],
            occurrence: EventOccurrenceService::find($series->event, Date::parse('2027-01-11 20:00:00')),
        );

        $this->assertSame(2, EventRegistration::query()
            ->where('user_id', $member->getKey())
            ->where('status', EventRegistrationStatus::ATTENDED)
            ->count());
        $this->assertSame(
            [$this->storeOccurrence($series->event, '2027-01-11 20:00:00')->getKey()],
            TrainingRecord::query()->where('user_id', $member->getKey())->pluck('event_occurrence_id')->all(),
        );
    }

    public function test_removing_the_plan_keeps_its_evolutions_and_makes_no_more(): void
    {
        $series = $this->makeSeries(['lookahead_days' => 7]);
        EvolutionService::generateForSeries($series);
        $event = $series->event;

        $series->delete();

        $this->assertSame(1, $event->evolutions()->count());
        $this->assertSame(0, EvolutionSeries::query()->count());
    }
}
