<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\Evolutions;

use App\Filament\App\Resources\EventResource\Pages\EditEvent;
use App\Filament\App\Resources\EventResource\Pages\ListEvents;
use App\Filament\App\Resources\EventResource\Pages\ViewEvent;
use App\Filament\App\Resources\Evolutions\Pages\CreateEvolution;
use App\Filament\App\Resources\Evolutions\Pages\EditEvolution;
use App\Filament\App\Resources\Evolutions\Pages\ListEvolutions;
use App\Filament\App\Resources\Evolutions\Pages\ViewEvolution;
use App\Models\Calendar;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\EvolutionSeries;
use App\Models\User;
use App\Notifications\Tenant\EvolutionScheduled;
use App\Services\EvolutionService;
use Filament\Actions\Testing\TestAction;
use Generator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;
use Tests\Traits\BuildsEvolutionSeries;

class RepeatingEvolutionTest extends TenantTestCase
{
    use BuildsChainOfCommand;
    use BuildsEvolutionSeries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();
    }

    /**
     * @return Generator<string, array{string, bool}>
     */
    public static function dates(): Generator
    {
        yield 'a date whose evolution takes a report' => ['2027-01-04 20:00:00', false];
        yield 'a date whose evolution takes no report' => ['2027-01-11 20:00:00', true];
        yield 'a date with no evolution' => ['2027-01-18 20:00:00', true];
    }

    /**
     * @return Generator<string, array{string, bool}>
     */
    public static function actors(): Generator
    {
        yield 'the leader of the unit' => ['unit leader', true];
        yield 'the leader of a parent unit' => ['parent leader', true];
        yield 'staff' => ['staff', true];
        yield 'a member of the unit' => ['member', false];
    }

    #[DataProvider('dates')]
    public function test_take_attendance_is_offered_by_the_date_being_viewed(string $starts, bool $offered): void
    {
        $event = $this->decoratedDrillNight();
        $this->actingAsSuperAdmin();

        $page = Livewire::withQueryParams(['occurrence' => Date::parse($starts)->getTimestamp()])
            ->test(ViewEvent::class, ['record' => $event->getKey()]);

        $offered
            ? $page->assertActionVisible('takeAttendance')
            : $page->assertActionHidden('takeAttendance');
    }

    public function test_take_attendance_leaves_out_the_dates_a_report_takes_the_roll_of(): void
    {
        $event = $this->decoratedDrillNight();
        $this->actingAsSuperAdmin();

        Livewire::test(ListEvents::class)
            ->mountAction(TestAction::make('takeAttendance')->table($event))
            ->assertFormFieldExists('occurrence', fn ($field): bool => array_keys($field->getOptions()) === [
                Date::parse('2027-01-18 20:00:00')->toIso8601String(),
                Date::parse('2027-01-11 20:00:00')->toIso8601String(),
            ]);
    }

    public function test_the_training_record_switch_is_hidden_on_an_event_with_a_series_plan(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries();
        $this->actingAsSuperAdmin();

        Livewire::test(EditEvent::class, ['record' => $series->event_id])
            ->assertFormFieldHidden('creates_training_record');
    }

    public function test_a_leader_schedules_an_evolution_on_every_date_of_a_repeating_event(): void
    {
        Notification::fake();
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $leader = $this->member($this->company, $this->commander);
        $member = $this->member($this->platoon, $this->rifleman);
        $this->actingAs($leader);
        $calendar = Calendar::factory()->createQuietly();

        Livewire::test(CreateEvolution::class)
            ->fillForm([
                'name' => 'Drill Night',
                'objective' => 'Hold the weekly drill.',
                'calendar_id' => $calendar->getKey(),
                'starts' => '2027-01-04 20:00:00',
                'ends' => '2027-01-04 22:00:00',
                'repeats' => true,
                'schedule.frequency' => ScheduleFrequency::WEEKLY->value,
                'schedule.interval' => 1,
                'schedule.by_day' => ['MO'],
                'schedule.end_type' => ScheduleEndType::NEVER->value,
                'lookahead_days' => 14,
                'units' => [$this->platoon->getKey()],
                'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION,
            ])
            ->call('create')
            ->assertHasNoErrors();

        $series = EvolutionSeries::query()->sole();

        $this->assertSame('Drill Night', $series->event->name);
        $this->assertTrue($series->event->repeats);
        $this->assertSame(ScheduleFrequency::WEEKLY, $series->event->schedule->frequency);
        $this->assertSame(14, $series->lookahead_days);
        $this->assertSame(EvolutionReportMode::WHOLE_EVOLUTION, $series->report_mode);
        $this->assertSame([$this->platoon->getKey()], $series->units->modelKeys());
        $this->assertTrue($series->author->is($leader));
        $this->assertSame(2, $series->event->evolutions()->count());
        Notification::assertSentToTimes($member, EvolutionScheduled::class, 1);
    }

    public function test_the_list_shows_each_evolution_of_a_series_and_finds_it_by_name(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries();
        $series->event->update(['name' => 'Drill Night']);
        EvolutionService::generateForSeries($series);
        $other = Evolution::factory()->createQuietly();
        $this->actingAsSuperAdmin();

        $evolutions = $series->event->evolutions()->get();

        Livewire::test(ListEvolutions::class)
            ->assertCanSeeTableRecords($evolutions)
            ->assertTableColumnStateSet(
                'starts',
                $this->storeOccurrence($series->event, '2027-01-11 20:00:00')->starts,
                $this->evolutionOn($series->event, '2027-01-11 20:00:00'),
            )
            ->searchTable('Drill Night')
            ->assertCanSeeTableRecords($evolutions)
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_the_list_orders_evolutions_by_their_own_date(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries();
        EvolutionService::generateForSeries($series);
        $between = Evolution::factory()->createQuietly();
        $between->event->update(['starts' => Date::parse('2027-01-06 09:00:00')]);
        $this->actingAsSuperAdmin();

        Livewire::test(ListEvolutions::class)
            ->assertCanSeeTableRecords([
                $this->evolutionOn($series->event, '2027-01-25 20:00:00'),
                $this->evolutionOn($series->event, '2027-01-18 20:00:00'),
                $this->evolutionOn($series->event, '2027-01-11 20:00:00'),
                $between,
                $this->evolutionOn($series->event, '2027-01-04 20:00:00'),
            ], inOrder: true);
    }

    #[DataProvider('actors')]
    public function test_the_series_answers_to_whoever_may_act_for_every_named_unit(string $actor, bool $manages): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries([], $this->platoon);
        EvolutionService::generateForSeries($series);
        $this->actingAs($this->actor($actor));

        $page = Livewire::test(ViewEvolution::class, [
            'record' => $this->evolutionOn($series->event, '2027-01-04 20:00:00')?->getKey(),
        ])->assertOk();

        $manages
            ? $page->assertActionVisible('editSeries')->assertActionVisible('removeSeries')
            : $page->assertActionHidden('editSeries')->assertActionHidden('removeSeries');
    }

    public function test_the_series_actions_are_not_offered_on_a_one_time_evolution(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($this->staff());

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->assertActionHidden('editSeries')
            ->assertActionHidden('removeSeries');
    }

    public function test_editing_the_series_changes_only_the_dates_without_an_evolution(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries(['objective' => 'Drill.', 'lookahead_days' => 7], $this->platoon);
        EvolutionService::generateForSeries($series);
        $made = $this->evolutionOn($series->event, '2027-01-04 20:00:00');
        $this->actingAs($this->member($this->company, $this->commander));

        Livewire::test(ViewEvolution::class, ['record' => $made?->getKey()])
            ->callAction('editSeries', [
                'objective' => 'Drill with live fire.',
                'units' => [$this->company->getKey()],
                'lookahead_days' => 14,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Drill.', $made?->refresh()->objective);
        $this->assertSame([$this->platoon->getKey()], $made->units->modelKeys());
        $this->assertSame(
            'Drill with live fire.',
            $this->evolutionOn($series->event, '2027-01-11 20:00:00')?->objective,
        );
        $this->assertSame([$this->company->getKey()], $series->refresh()->units->modelKeys());
    }

    public function test_removing_the_series_keeps_the_evolutions_already_made(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries([], $this->platoon);
        EvolutionService::generateForSeries($series);
        $this->actingAs($this->staff());

        Livewire::test(ViewEvolution::class, [
            'record' => $this->evolutionOn($series->event, '2027-01-04 20:00:00')?->getKey(),
        ])
            ->callAction('removeSeries')
            ->assertHasNoActionErrors()
            ->assertActionHidden('editSeries');

        $this->assertSame(0, EvolutionSeries::query()->count());
        $this->assertSame(4, Evolution::query()->where('event_id', $series->event_id)->count());
    }

    public function test_editing_one_date_of_a_series_leaves_the_repeating_event_alone(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries([], $this->platoon);
        EvolutionService::generateForSeries($series);
        $evolution = $this->evolutionOn($series->event, '2027-01-11 20:00:00');
        $starts = $series->event->starts->copy();
        $this->actingAs($this->staff());

        Livewire::test(EditEvolution::class, ['record' => $evolution?->getKey()])
            ->assertFormFieldDisabled('starts')
            ->assertFormFieldDisabled('name')
            ->fillForm(['objective' => 'Night drill.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Night drill.', $evolution?->refresh()->objective);
        $this->assertTrue($starts->equalTo($series->event->refresh()->starts));
    }

    /**
     * Build a drill night with a reporting, a report-free, and a plain date.
     */
    protected function decoratedDrillNight(): Event
    {
        $this->travelTo(Date::parse('2027-01-20 12:00:00'));
        $event = $this->makeWeeklyEvent(Date::parse('2027-01-04 20:00:00'));

        Evolution::factory()->createQuietly([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $this->storeOccurrence($event, '2027-01-04 20:00:00')->getKey(),
            'report_mode' => EvolutionReportMode::PER_UNIT,
        ]);
        Evolution::factory()->withoutReport()->createQuietly([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $this->storeOccurrence($event, '2027-01-11 20:00:00')->getKey(),
        ]);

        return $event;
    }

    protected function actor(string $actor): User
    {
        return match ($actor) {
            'unit leader' => $this->member($this->platoon, $this->commander),
            'parent leader' => $this->member($this->company, $this->commander),
            'staff' => $this->staff(),
            default => $this->member($this->platoon, $this->rifleman),
        };
    }
}
