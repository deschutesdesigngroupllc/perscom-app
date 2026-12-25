<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Events\AfterActionReportAmended;
use App\Exceptions\AfterActionReportException;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportAmendment;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\RollState;
use App\Models\EventRegistration;
use App\Models\Evolution;
use App\Models\ServiceRecord;
use App\Models\User;
use App\Notifications\Tenant\AfterActionReportSubmitted;
use App\Services\AfterActionReportService;
use Generator;
use Illuminate\Support\Facades\Event as EventDispatcher;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class AfterActionReportAmendmentTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected User $leader;

    protected User $avery;

    protected User $blake;

    protected Evolution $evolution;

    protected AfterActionReport $report;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();

        $this->leader = $this->member($this->platoon, $this->commander);
        $this->avery = $this->member($this->platoon, $this->rifleman);
        $this->avery->update(['name' => 'Avery Stone']);
        $this->blake = $this->member($this->platoon, $this->rifleman);
        $this->blake->update(['name' => 'Blake Rivers']);

        $this->evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'record_type' => EvolutionRecordType::SERVICE,
        ]);

        $this->report = AfterActionReportService::start($this->leader, $this->evolution, $this->platoon);
        AfterActionReportService::save($this->report, ['summary' => 'As submitted.'], [
            $this->leader->getKey() => RollState::PRESENT,
            $this->avery->getKey() => RollState::ABSENT,
            $this->blake->getKey() => RollState::PRESENT,
        ]);
        AfterActionReportService::submit($this->leader, $this->report);
    }

    /**
     * @return Generator<string, array{string, bool}>
     */
    public static function amenders(): Generator
    {
        yield 'the leader of the unit' => ['unit leader', true];
        yield 'the leader of a parent unit' => ['parent leader', true];
        yield 'staff' => ['staff', true];
        yield 'the leader of an unrelated unit' => ['unrelated leader', false];
        yield 'a member on the roll' => ['member', false];
    }

    #[DataProvider('amenders')]
    public function test_who_may_amend_a_submitted_report(string $amender, bool $allowed): void
    {
        $user = match ($amender) {
            'unit leader' => $this->leader,
            'parent leader' => $this->member($this->company, $this->commander),
            'staff' => $this->staff(),
            'unrelated leader' => $this->member($this->otherCompany, $this->commander),
            default => $this->avery,
        };

        $this->assertSame($allowed, AfterActionReportService::canAmend($user, $this->report));
        $this->assertSame($allowed, $user->can('amend', $this->report));
    }

    public function test_a_member_who_may_not_amend_is_refused(): void
    {
        $this->expectExceptionObject(AfterActionReportException::cannotAmend());

        AfterActionReportService::amend($this->avery, $this->report, ['summary' => 'Changed.'], $this->roll());
    }

    public function test_a_draft_cannot_be_amended(): void
    {
        $draft = AfterActionReportService::start(
            $this->leader,
            Evolution::factory()->forUnits($this->platoon)->createQuietly(),
            $this->platoon,
        );

        $this->assertFalse(AfterActionReportService::canAmend($this->leader, $draft));
        $this->expectExceptionObject(AfterActionReportException::notSubmitted());

        AfterActionReportService::amend($this->leader, $draft, [], []);
    }

    public function test_amending_updates_the_sections(): void
    {
        $report = AfterActionReportService::amend(
            $this->leader,
            $this->report,
            ['summary' => 'Corrected.', 'improve' => 'Start on time.'],
            $this->roll(),
        );

        $this->assertSame('Corrected.', $report->refresh()->summary);
        $this->assertSame('Start on time.', $report->improve);
    }

    public function test_amending_the_roll_updates_attendance_at_the_event(): void
    {
        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->avery->getKey() => RollState::PRESENT,
            $this->blake->getKey() => RollState::EXCUSED,
        ]));

        $this->assertSame(EventRegistrationStatus::ATTENDED, $this->attendanceOf($this->avery));
        $this->assertSame(EventRegistrationStatus::EXCUSED, $this->attendanceOf($this->blake));
    }

    public function test_a_member_no_longer_present_loses_the_record_the_evolution_gave_them(): void
    {
        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->blake->getKey() => RollState::ABSENT,
        ]));

        $this->assertSame(0, $this->recordsOf($this->blake));
        $this->assertSame(1, $this->recordsOf($this->leader));
    }

    public function test_a_member_now_present_receives_the_record_the_evolution_produces(): void
    {
        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->avery->getKey() => RollState::PRESENT,
        ]));

        $this->assertSame(1, $this->recordsOf($this->avery));
    }

    public function test_amending_leaves_records_entered_by_hand_alone(): void
    {
        $byHand = ServiceRecord::factory()->createQuietly(['user_id' => $this->blake->getKey()]);

        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->blake->getKey() => RollState::ABSENT,
        ]));

        $this->assertModelExists($byHand);
    }

    public function test_a_member_taken_off_the_roll_loses_the_record(): void
    {
        $guest = $this->member($this->otherCompany, $this->rifleman);
        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $guest->getKey() => RollState::PRESENT,
        ]));

        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll());

        $this->assertSame(0, $this->recordsOf($guest));
        $this->assertDatabaseMissing('after_action_report_rolls', ['user_id' => $guest->getKey()]);
    }

    public function test_every_member_must_stay_marked(): void
    {
        $this->expectExceptionObject(AfterActionReportException::rollIncomplete(1, 'saving'));

        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->avery->getKey() => null,
        ]));
    }

    public function test_an_amendment_logs_who_made_it_and_what_changed(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $guest = $this->member($this->otherCompany, $this->rifleman);
        $guest->update(['name' => 'Casey Lane']);

        AfterActionReportService::amend($companyLeader, $this->report, ['summary' => 'Corrected.'], $this->roll([
            $this->avery->getKey() => RollState::PRESENT,
            $guest->getKey() => RollState::EXCUSED,
        ]));

        $amendment = AfterActionReportAmendment::query()->sole();
        $this->assertTrue($amendment->report->is($this->report));
        $this->assertTrue($amendment->user->is($companyLeader));
        $this->assertNotNull($amendment->created_at);
        $this->assertSame(['summary'], data_get($amendment->changeset, 'sections'));
        $roll = collect(data_get($amendment->changeset, 'roll'))->keyBy('user_id');
        $this->assertCount(2, $roll);
        $this->assertSame('Avery Stone', $roll[$this->avery->getKey()]['name']);
        $this->assertSame('absent', $roll[$this->avery->getKey()]['from']);
        $this->assertSame('present', $roll[$this->avery->getKey()]['to']);
        $this->assertSame('Casey Lane', $roll[$guest->getKey()]['name']);
        $this->assertNull($roll[$guest->getKey()]['from']);
        $this->assertSame('excused', $roll[$guest->getKey()]['to']);
        $this->assertEqualsCanonicalizing([
            'Updated Summary',
            'Marked Avery Stone Present (was Absent)',
            'Added Casey Lane to the roll as Excused',
        ], $amendment->describe());
    }

    public function test_nothing_is_logged_when_nothing_changed(): void
    {
        EventDispatcher::fake([AfterActionReportAmended::class]);

        AfterActionReportService::amend($this->leader, $this->report, ['summary' => 'As submitted.'], $this->roll());

        $this->assertSame(0, AfterActionReportAmendment::query()->count());
        EventDispatcher::assertNotDispatched(AfterActionReportAmended::class);
    }

    public function test_an_amendment_announces_itself_so_absences_can_be_recounted(): void
    {
        EventDispatcher::fake([AfterActionReportAmended::class]);

        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->avery->getKey() => RollState::EXCUSED,
        ]));

        EventDispatcher::assertDispatched(
            AfterActionReportAmended::class,
            fn (AfterActionReportAmended $event): bool => $event->report->is($this->report)
                && $event->amendment->changedRoll(),
        );
    }

    public function test_amending_a_returned_report_submits_it_again_and_tells_the_next_leader_up(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        AfterActionReportService::returnForCorrection($companyLeader, $this->report, 'Avery was there.');
        Notification::fake();

        $report = AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->avery->getKey() => RollState::PRESENT,
        ]));

        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->refresh()->status);
        $this->assertTrue($report->submittedBy->is($this->leader));
        Notification::assertSentTo($companyLeader, AfterActionReportSubmitted::class);
    }

    public function test_amending_a_reviewed_report_leaves_it_reviewed(): void
    {
        AfterActionReportService::review($this->staff(), $this->report);

        $report = AfterActionReportService::amend(
            $this->leader,
            $this->report,
            ['summary' => 'Corrected.'],
            $this->roll(),
        );

        $this->assertSame(AfterActionReportStatus::REVIEWED, $report->refresh()->status);
    }

    public function test_amending_a_reviewed_report_still_resyncs_its_records(): void
    {
        AfterActionReportService::review($this->staff(), $this->report);

        AfterActionReportService::amend($this->leader, $this->report, [], $this->roll([
            $this->avery->getKey() => RollState::PRESENT,
            $this->blake->getKey() => RollState::ABSENT,
        ]));

        $this->assertSame(1, $this->recordsOf($this->avery));
        $this->assertSame(0, $this->recordsOf($this->blake));
    }

    /**
     * Get the roll as submitted, with the given members marked otherwise.
     *
     * @param  array<int, RollState|null>  $changes
     * @return array<int, RollState|null>
     */
    protected function roll(array $changes = []): array
    {
        return array_replace([
            $this->leader->getKey() => RollState::PRESENT,
            $this->avery->getKey() => RollState::ABSENT,
            $this->blake->getKey() => RollState::PRESENT,
        ], $changes);
    }

    protected function recordsOf(User $user): int
    {
        return ServiceRecord::query()
            ->where('evolution_id', $this->evolution->getKey())
            ->where('user_id', $user->getKey())
            ->count();
    }

    protected function attendanceOf(User $user): ?EventRegistrationStatus
    {
        return EventRegistration::query()
            ->where('event_id', $this->evolution->event_id)
            ->where('user_id', $user->getKey())
            ->sole()
            ->status;
    }
}
