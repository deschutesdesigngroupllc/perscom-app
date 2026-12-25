<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Exceptions\AfterActionReportException;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\RollState;
use App\Models\EventRegistration;
use App\Models\Evolution;
use App\Models\Rank;
use App\Models\RankRequirement;
use App\Models\User;
use App\Services\AfterActionReportService;
use App\Services\EventAttendanceService;
use App\Services\EvolutionService;
use App\Services\PromotionEligibilityService;
use Generator;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;
use Tests\Traits\BuildsEvolutionSeries;

class AfterActionReportServiceTest extends TenantTestCase
{
    use BuildsChainOfCommand;
    use BuildsEvolutionSeries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();
    }

    /**
     * @return Generator<string, array{string, bool, bool}>
     */
    public static function readers(): Generator
    {
        yield 'the author' => ['author', true, true];
        yield 'the leader of the unit' => ['unit leader', true, true];
        yield 'the leader of a parent unit' => ['parent leader', true, true];
        yield 'staff' => ['staff', true, true];
        yield 'a member on the roll' => ['member', false, true];
        yield 'a member of the unit left off the roll' => ['unlisted member', false, false];
        yield 'the leader of an unrelated unit' => ['unrelated leader', false, false];
        yield 'a member of another unit' => ['outsider', false, false];
    }

    public function test_starting_a_report_pre_fills_the_objective_and_the_roll(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $this->member($this->otherCompany, $this->rifleman);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'objective' => 'Qualify every member on the service rifle.',
        ]);

        $report = AfterActionReportService::start($leader, $evolution, $this->platoon);

        $this->assertSame(AfterActionReportStatus::DRAFT, $report->status);
        $this->assertSame('Qualify every member on the service rifle.', $report->objective);
        $this->assertTrue($report->author->is($leader));
        $this->assertTrue($report->unit->is($this->platoon));
        $this->assertEqualsCanonicalizing(
            [$leader->getKey(), $rifleman->getKey()],
            $report->roll->pluck('user_id')->all(),
        );
    }

    public function test_members_who_checked_in_start_present_and_the_rest_are_left_unmarked(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $checkedIn = $this->member($this->platoon, $this->rifleman);
        $going = $this->member($this->platoon, $this->rifleman);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        EventAttendanceService::recordAttendance($evolution->event, [$checkedIn->getKey()]);
        $evolution->event->registrations()->attach($going->getKey(), ['status' => EventRegistrationStatus::GOING]);

        $report = AfterActionReportService::start($leader, $evolution, $this->platoon);

        $this->assertSame(RollState::PRESENT, $this->stateOf($report, $checkedIn));
        $this->assertNull($this->stateOf($report, $going));
        $this->assertNull($this->stateOf($report, $leader));
    }

    public function test_a_report_for_the_whole_evolution_expects_every_participating_unit(): void
    {
        $staff = $this->staff();
        $inCompany = $this->member($this->company, $this->rifleman);
        $inPlatoon = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->wholeEvolution();

        $report = AfterActionReportService::start($staff, $evolution);

        $this->assertNull($report->unit_id);
        $this->assertEqualsCanonicalizing(
            [$inCompany->getKey(), $inPlatoon->getKey()],
            $report->roll->pluck('user_id')->all(),
        );
    }

    public function test_a_report_cannot_be_started_when_the_evolution_takes_none(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->withoutReport()->createQuietly();

        $this->expectExceptionObject(AfterActionReportException::noReportNeeded());

        AfterActionReportService::start($this->staff(), $evolution, $this->platoon);
    }

    public function test_a_report_cannot_be_started_for_a_cancelled_date(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries([], $this->platoon);
        EvolutionService::generateForSeries($series);
        $evolution = $this->evolutionOn($series->event, '2027-01-04 20:00:00');
        $evolution->occurrence->update(['cancelled_at' => now()]);

        $this->expectExceptionObject(AfterActionReportException::evolutionCancelled());

        AfterActionReportService::start($this->staff(), $evolution->refresh(), $this->platoon);
    }

    public function test_a_report_per_unit_needs_a_unit(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();

        $this->expectExceptionObject(AfterActionReportException::unitRequired());

        AfterActionReportService::start($this->staff(), $evolution);
    }

    public function test_a_report_cannot_be_started_for_a_unit_that_is_not_taking_part(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();

        $this->expectExceptionObject(AfterActionReportException::unitNotParticipating($this->otherCompany));

        AfterActionReportService::start($this->staff(), $evolution, $this->otherCompany);
    }

    public function test_a_report_for_the_whole_evolution_takes_no_unit(): void
    {
        $evolution = $this->wholeEvolution();

        $this->expectExceptionObject(AfterActionReportException::unitNotAllowed());

        AfterActionReportService::start($this->staff(), $evolution, $this->company);
    }

    public function test_a_member_cannot_file_for_a_unit_they_do_not_lead(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $unrelated = $this->member($this->otherCompany, $this->commander);

        $this->expectExceptionObject(AfterActionReportException::cannotFile($this->platoon));

        AfterActionReportService::start($unrelated, $evolution, $this->platoon);
    }

    public function test_a_member_cannot_file_for_an_evolution_whose_units_they_do_not_lead(): void
    {
        $evolution = $this->wholeEvolution();
        $unrelated = $this->member($this->otherCompany, $this->commander);

        $this->expectExceptionObject(AfterActionReportException::cannotFile());

        AfterActionReportService::start($unrelated, $evolution);
    }

    public function test_the_leader_of_a_parent_unit_can_file_for_the_unit(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $parentLeader = $this->member($this->company, $this->commander);

        $report = AfterActionReportService::start($parentLeader, $evolution, $this->platoon);

        $this->assertTrue($report->author->is($parentLeader));
    }

    public function test_the_leader_of_one_participating_unit_can_file_for_the_whole_evolution(): void
    {
        $evolution = Evolution::factory()
            ->forUnits($this->company, $this->otherCompany)
            ->createQuietly(['report_mode' => EvolutionReportMode::WHOLE_EVOLUTION]);
        $leader = $this->member($this->otherCompany, $this->commander);

        $report = AfterActionReportService::start($leader, $evolution);

        $this->assertTrue($report->author->is($leader));
    }

    public function test_only_one_report_exists_per_unit(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon, $this->otherCompany)->createQuietly();
        $staff = $this->staff();
        AfterActionReportService::start($staff, $evolution, $this->platoon);
        AfterActionReportService::start($staff, $evolution, $this->otherCompany);

        $this->expectExceptionObject(AfterActionReportException::alreadyFiled($this->platoon));

        AfterActionReportService::start($staff, $evolution, $this->platoon);
    }

    public function test_only_one_report_exists_for_the_whole_evolution(): void
    {
        $evolution = $this->wholeEvolution();
        $staff = $this->staff();
        AfterActionReportService::start($staff, $evolution);

        $this->expectExceptionObject(AfterActionReportException::alreadyFiled());

        AfterActionReportService::start($staff, $evolution);
    }

    public function test_saving_a_draft_keeps_its_sections_and_roll_states(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $report = $this->draft($leader);

        AfterActionReportService::save($report, [
            'summary' => 'Two relays fired before the weather closed the range.',
            'sustain' => 'Range safety briefs.',
            'improve' => 'Start an hour earlier.',
        ], [
            $leader->getKey() => RollState::PRESENT,
            $rifleman->getKey() => 'excused',
        ]);

        $report->refresh();
        $this->assertSame(AfterActionReportStatus::DRAFT, $report->status);
        $this->assertSame('Two relays fired before the weather closed the range.', $report->summary);
        $this->assertSame('Range safety briefs.', $report->sustain);
        $this->assertSame('Start an hour earlier.', $report->improve);
        $this->assertSame(RollState::PRESENT, $this->stateOf($report, $leader));
        $this->assertSame(RollState::EXCUSED, $this->stateOf($report, $rifleman));
    }

    public function test_a_member_who_was_not_expected_can_be_added_to_the_roll_and_removed_again(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $guest = $this->member($this->otherCompany, $this->rifleman);
        $report = $this->draft($leader);

        AfterActionReportService::save($report, [], [$guest->getKey() => RollState::PRESENT]);

        $this->assertSame(RollState::PRESENT, $this->stateOf($report, $guest));

        AfterActionReportService::save($report, [], [$leader->getKey() => RollState::PRESENT]);

        $this->assertSame([$leader->getKey()], $report->roll()->pluck('user_id')->all());
    }

    public function test_an_expected_member_left_out_of_a_save_stays_on_the_roll(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $report = $this->draft($leader);

        AfterActionReportService::save($report, [], [$leader->getKey() => RollState::PRESENT]);

        $this->assertDatabaseHas('after_action_report_rolls', [
            'after_action_report_id' => $report->getKey(),
            'user_id' => $rifleman->getKey(),
            'state' => null,
        ]);
    }

    public function test_a_report_cannot_be_submitted_until_every_member_is_marked(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $this->member($this->platoon, $this->rifleman);
        $report = $this->draft($leader);
        AfterActionReportService::save($report, [], [$leader->getKey() => RollState::PRESENT]);

        $this->expectExceptionObject(AfterActionReportException::rollIncomplete(1));

        AfterActionReportService::submit($leader, $report);
    }

    public function test_submitting_records_the_roll_as_attendance_at_the_event(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $present = $this->member($this->platoon, $this->rifleman);
        $excused = $this->member($this->platoon, $this->rifleman);
        $absent = $this->member($this->platoon, $this->rifleman);
        $report = $this->draft($leader);
        AfterActionReportService::save($report, [], [
            $leader->getKey() => RollState::PRESENT,
            $present->getKey() => RollState::PRESENT,
            $excused->getKey() => RollState::EXCUSED,
            $absent->getKey() => RollState::ABSENT,
        ]);

        $report = AfterActionReportService::submit($leader, $report);

        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->status);
        $this->assertTrue($report->submittedBy->is($leader));
        $this->assertNotNull($report->submitted_at);
        $eventId = $report->evolution->event_id;
        $this->assertSame(EventRegistrationStatus::ATTENDED, $this->attendanceOf($eventId, $present));
        $this->assertSame(EventRegistrationStatus::EXCUSED, $this->attendanceOf($eventId, $excused));
        $this->assertSame(EventRegistrationStatus::NO_SHOW, $this->attendanceOf($eventId, $absent));
    }

    public function test_submitting_keeps_when_a_member_checked_in(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $checkedInAt = now()->subHour()->startOfSecond();
        $evolution->event->registrations()->attach($leader->getKey(), [
            'status' => EventRegistrationStatus::ATTENDED,
            'checked_in_at' => $checkedInAt,
        ]);
        $report = AfterActionReportService::start($leader, $evolution, $this->platoon);

        AfterActionReportService::submit($leader, $report);

        $registration = EventRegistration::query()
            ->where('event_id', $evolution->event_id)
            ->where('user_id', $leader->getKey())
            ->sole();
        $this->assertSame(EventRegistrationStatus::ATTENDED, $registration->status);
        $this->assertTrue($checkedInAt->equalTo($registration->checked_in_at));
    }

    public function test_submitting_records_attendance_on_the_date_the_evolution_was_made_for(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $leader = $this->member($this->platoon, $this->commander);
        $series = $this->makeSeries([], $this->platoon);
        EvolutionService::generateForSeries($series);
        $evolution = $this->evolutionOn($series->event, '2027-01-11 20:00:00');
        $report = AfterActionReportService::start($leader, $evolution, $this->platoon);
        AfterActionReportService::save($report, [], [$leader->getKey() => RollState::ABSENT]);

        AfterActionReportService::submit($leader, $report);

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $series->event_id,
            'event_occurrence_id' => $evolution->event_occurrence_id,
            'user_id' => $leader->getKey(),
            'status' => EventRegistrationStatus::NO_SHOW->value,
        ]);
        $this->assertSame(1, EventRegistration::query()->where('event_id', $series->event_id)->count());
    }

    public function test_a_submitted_report_cannot_be_saved_or_submitted_again(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $report = $this->draft($leader);
        AfterActionReportService::save($report, [], [$leader->getKey() => RollState::PRESENT]);
        AfterActionReportService::submit($leader, $report);

        $this->expectExceptionObject(AfterActionReportException::notADraft());

        AfterActionReportService::save($report, ['summary' => 'Changed after the fact.'], []);
    }

    public function test_being_marked_present_counts_toward_promotion_and_being_excused_does_not(): void
    {
        $senior = Rank::factory()->createQuietly(['order' => 1]);
        $junior = Rank::factory()->createQuietly(['order' => 2]);
        RankRequirement::factory()->createQuietly(['rank_id' => $senior->getKey(), 'min_events_attended_90d' => 1]);
        $leader = $this->member($this->platoon, $this->commander);
        $present = $this->member($this->platoon, $this->rifleman);
        $excused = $this->member($this->platoon, $this->rifleman);
        $present->update(['rank_id' => $junior->getKey()]);
        $excused->update(['rank_id' => $junior->getKey()]);
        $report = $this->draft($leader);
        AfterActionReportService::save($report, [], [
            $leader->getKey() => RollState::PRESENT,
            $present->getKey() => RollState::PRESENT,
            $excused->getKey() => RollState::EXCUSED,
        ]);

        AfterActionReportService::submit($leader, $report);

        $this->assertTrue(PromotionEligibilityService::evaluate($present->refresh())->eligible);
        $this->assertFalse(PromotionEligibilityService::evaluate($excused->refresh())->eligible);
    }

    #[DataProvider('readers')]
    public function test_who_may_read_a_report(string $reader, bool $readsDraft, bool $readsSubmitted): void
    {
        $author = $this->member($this->platoon, $this->commander);
        $user = $this->reader($reader, $author);
        $unlisted = $reader === 'unlisted member' ? $user : null;
        $report = $this->draft($author);
        $report->roll()->where('user_id', $unlisted?->getKey())->delete();

        $this->assertSame($readsDraft, AfterActionReportService::canRead($user, $report));
        $this->assertSame($readsDraft, $this->listed($user, $report));

        $report->roll()->whereNull('state')->update(['state' => RollState::PRESENT]);
        AfterActionReportService::submit($author, $report);

        $this->assertSame($readsSubmitted, AfterActionReportService::canRead($user, $report));
        $this->assertSame($readsSubmitted, $this->listed($user, $report));
    }

    public function test_a_report_for_the_whole_evolution_is_read_by_the_chain_of_any_participating_unit(): void
    {
        $evolution = Evolution::factory()
            ->forUnits($this->platoon, $this->otherCompany)
            ->createQuietly(['report_mode' => EvolutionReportMode::WHOLE_EVOLUTION]);
        $report = AfterActionReportService::start($this->staff(), $evolution);
        $leader = $this->member($this->otherCompany, $this->commander);
        $above = $this->member($this->battalion, $this->commander);
        $outsider = User::factory()->unassigned()->createQuietly();

        $this->assertTrue(AfterActionReportService::canRead($leader, $report));
        $this->assertTrue(AfterActionReportService::canRead($above, $report));
        $this->assertFalse(AfterActionReportService::canRead($outsider, $report));
        $this->assertTrue($this->listed($above, $report));
        $this->assertFalse($this->listed($outsider, $report));
    }

    public function test_the_next_leaders_up_are_told_without_the_author(): void
    {
        $author = $this->member($this->company, $this->commander);
        $companyPeer = $this->member($this->company, $this->commander);
        $battalionLeader = $this->member($this->battalion, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $report = AfterActionReportService::start($author, $evolution, $this->platoon);

        $superiors = AfterActionReportService::superiors($report);

        $this->assertSame([$companyPeer->getKey()], $superiors->modelKeys());
        $this->assertNotContains($battalionLeader->getKey(), $superiors->modelKeys());
    }

    protected function wholeEvolution(): Evolution
    {
        return Evolution::factory()
            ->forUnits($this->company)
            ->createQuietly(['report_mode' => EvolutionReportMode::WHOLE_EVOLUTION]);
    }

    /**
     * Start a draft for the platoon, written by the given leader.
     */
    protected function draft(User $author): AfterActionReport
    {
        return AfterActionReportService::start(
            $author,
            Evolution::factory()->forUnits($this->platoon)->createQuietly(),
            $this->platoon,
        );
    }

    protected function reader(string $reader, User $author): User
    {
        return match ($reader) {
            'author' => $author,
            'unit leader' => $this->member($this->platoon, $this->commander),
            'parent leader' => $this->member($this->company, $this->commander),
            'unrelated leader' => $this->member($this->otherCompany, $this->commander),
            'staff' => $this->staff(),
            'member', 'unlisted member' => $this->member($this->platoon, $this->rifleman),
            default => $this->member($this->otherCompany, $this->rifleman),
        };
    }

    /**
     * Determine whether the member's list of reports holds the report.
     */
    protected function listed(User $user, AfterActionReport $report): bool
    {
        return $user->can('viewEvery', AfterActionReport::class)
            || AfterActionReport::query()->readableBy($user)->whereKey($report->getKey())->exists();
    }

    protected function stateOf(AfterActionReport $report, User $user): ?RollState
    {
        return AfterActionReportRoll::query()
            ->where('after_action_report_id', $report->getKey())
            ->where('user_id', $user->getKey())
            ->sole()
            ->getAttribute('state');
    }

    protected function attendanceOf(int $eventId, User $user): ?EventRegistrationStatus
    {
        return EventRegistration::query()
            ->where('event_id', $eventId)
            ->where('user_id', $user->getKey())
            ->sole()
            ->status;
    }
}
