<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Models\AfterActionReport;
use App\Models\CombatRecord;
use App\Models\Competency;
use App\Models\Credential;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\ServiceRecord;
use App\Models\TrainingRecord;
use App\Models\User;
use App\Notifications\Tenant\NewCombatRecord;
use App\Services\AfterActionReportService;
use App\Services\DerivedRecordService;
use App\Services\EventAttendanceService;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;
use Tests\Traits\MakesRegistrationEvents;

class DerivedRecordServiceTest extends TenantTestCase
{
    use BuildsChainOfCommand;
    use MakesRegistrationEvents;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();
    }

    /**
     * @return Generator<string, array{EvolutionRecordType, class-string<Model>}>
     */
    public static function recordTypes(): Generator
    {
        yield 'training' => [EvolutionRecordType::TRAINING, TrainingRecord::class];
        yield 'combat' => [EvolutionRecordType::COMBAT, CombatRecord::class];
        yield 'service' => [EvolutionRecordType::SERVICE, ServiceRecord::class];
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function otherAttendance(): Generator
    {
        yield 'a no-show' => ['noShow'];
        yield 'excused' => ['excused'];
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('recordTypes')]
    public function test_a_present_member_receives_the_record_the_evolution_produces(
        EvolutionRecordType $type,
        string $model,
    ): void {
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution($type, 'Completed the live-fire range.');
        $report = $this->submittedReport($evolution, $leader, [$rifleman->getKey() => RollState::PRESENT]);

        DerivedRecordService::syncForReport($report);

        $record = $model::query()->sole();
        $this->assertSame($rifleman->getKey(), (int) $record->getAttribute('user_id'));
        $this->assertSame($evolution->getKey(), (int) $record->getAttribute('evolution_id'));
        $this->assertSame($leader->getKey(), (int) $record->getAttribute('author_id'));
        $this->assertSame('Completed the live-fire range.', $record->getAttribute('text'));
    }

    public function test_a_training_record_links_the_event_and_grants_what_the_catalog_entry_grants(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $competency = Competency::factory()->createQuietly();
        $credential = Credential::factory()->createQuietly(['validity_days' => 30]);
        $entry = EvolutionCatalog::factory()->producing(EvolutionRecordType::TRAINING)->createQuietly();
        $entry->competencies()->attach($competency);
        $entry->credentials()->attach($credential);
        $evolution = Evolution::factory()->fromCatalog($entry)->forUnits($this->platoon)->createQuietly([
            'event_id' => $this->makeOneTimeEvent(Date::parse('2027-03-01 18:00:00'))->getKey(),
        ]);
        $report = $this->submittedReport($evolution, $leader, [$leader->getKey() => RollState::PRESENT]);

        DerivedRecordService::syncForReport($report);

        $record = TrainingRecord::query()->sole();
        $this->assertSame($evolution->event_id, (int) $record->event_id);
        $this->assertTrue($record->competencies->contains($competency));
        $issued = $record->credentials->sole();
        $this->assertTrue($issued->is($credential));
        $this->assertTrue(Date::parse('2027-03-01 18:00:00')->equalTo($issued->pivot->issued_at));
        $this->assertTrue(Date::parse('2027-03-31 18:00:00')->equalTo($issued->pivot->expires_at));
    }

    public function test_record_text_defaults_to_a_sentence_naming_the_evolution_and_its_date(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'event_id' => $this->makeOneTimeEvent(Date::parse('2027-03-01 18:00:00'), ['name' => 'Range Day']),
            'record_type' => EvolutionRecordType::SERVICE,
        ]);
        $report = $this->submittedReport($evolution, $leader, [$leader->getKey() => RollState::PRESENT]);

        DerivedRecordService::syncForReport($report);

        $this->assertSame('Attended Range Day on Mon, Mar 1, 2027.', ServiceRecord::query()->sole()->text);
    }

    public function test_an_evolution_that_produces_no_record_creates_none(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = $this->evolution(EvolutionRecordType::NONE);
        $report = $this->submittedReport($evolution, $leader, [$leader->getKey() => RollState::PRESENT]);

        DerivedRecordService::syncForReport($report);

        $this->assertSame(0, $this->derivedRecordCount($evolution));
    }

    public function test_excused_and_absent_members_receive_no_record(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $excused = $this->member($this->platoon, $this->rifleman);
        $absent = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT);
        $report = $this->submittedReport($evolution, $leader, [
            $leader->getKey() => RollState::PRESENT,
            $excused->getKey() => RollState::EXCUSED,
            $absent->getKey() => RollState::ABSENT,
        ]);

        DerivedRecordService::syncForReport($report);

        $this->assertSame([$leader->getKey()], CombatRecord::query()->pluck('user_id')->all());
    }

    public function test_a_draft_report_produces_no_records(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT);
        $report = AfterActionReport::factory()
            ->for($evolution)
            ->forUnit($this->platoon)
            ->withRoll($leader)
            ->createQuietly(['author_id' => $leader->getKey()]);

        DerivedRecordService::syncForReport($report);

        $this->assertSame(0, $this->derivedRecordCount($evolution));
    }

    public function test_syncing_a_report_twice_creates_and_deletes_nothing(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = $this->evolution(EvolutionRecordType::TRAINING);
        $report = $this->submittedReport($evolution, $leader, [$leader->getKey() => RollState::PRESENT]);
        DerivedRecordService::syncForReport($report);
        $recordId = TrainingRecord::query()->sole()->getKey();

        DerivedRecordService::syncForReport($report);

        $this->assertSame($recordId, TrainingRecord::query()->sole()->getKey());
    }

    public function test_a_member_no_longer_marked_present_loses_the_record(): void
    {
        Queue::fake();
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = $this->evolution(EvolutionRecordType::SERVICE);
        $report = $this->submittedReport($evolution, $leader, [$leader->getKey() => RollState::PRESENT]);
        DerivedRecordService::syncForReport($report);
        $report->roll()->update(['state' => RollState::ABSENT]);

        DerivedRecordService::syncForReport($report);

        $this->assertSame(0, $this->derivedRecordCount($evolution));
    }

    public function test_changing_the_record_type_replaces_the_records(): void
    {
        Queue::fake();
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT);
        $report = $this->submittedReport($evolution, $leader, [$leader->getKey() => RollState::PRESENT]);
        DerivedRecordService::syncForReport($report);
        $evolution->update(['record_type' => EvolutionRecordType::SERVICE]);

        DerivedRecordService::syncForReport($report->refresh());

        $this->assertSame(0, CombatRecord::query()->count());
        $this->assertSame($leader->getKey(), ServiceRecord::query()->sole()->user_id);
    }

    public function test_records_entered_by_hand_are_never_removed(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $absent = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::SERVICE);
        $combat = CombatRecord::factory()->for($absent)->createQuietly();
        $service = ServiceRecord::factory()->for($absent)->createQuietly();
        $report = $this->submittedReport($evolution, $leader, [$absent->getKey() => RollState::ABSENT]);

        DerivedRecordService::syncForReport($report);

        $this->assertModelExists($combat);
        $this->assertModelExists($service);
    }

    public function test_a_derived_record_notifies_the_member_as_any_new_record_does(): void
    {
        Notification::fake();
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT);
        $report = $this->submittedReport($evolution, $leader, [$rifleman->getKey() => RollState::PRESENT]);

        DerivedRecordService::syncForReport($report);

        Notification::assertSentTo($rifleman, NewCombatRecord::class);
    }

    public function test_submitting_a_report_produces_the_records(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::TRAINING);
        $report = AfterActionReportService::start($leader, $evolution, $this->platoon);
        AfterActionReportService::save($report, [], [
            $leader->getKey() => RollState::PRESENT,
            $rifleman->getKey() => RollState::EXCUSED,
        ]);

        AfterActionReportService::submit($leader, $report);

        $record = TrainingRecord::query()->sole();
        $this->assertSame($leader->getKey(), $record->user_id);
        $this->assertSame($evolution->getKey(), $record->evolution_id);
        $this->assertSame($leader->getKey(), $record->author_id);
    }

    public function test_taking_attendance_produces_the_record_when_the_evolution_takes_no_report(): void
    {
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::SERVICE, report: false);

        EventAttendanceService::recordAttendance($evolution->event, [$rifleman->getKey()]);
        EventAttendanceService::recordAttendance($evolution->event, [$rifleman->getKey()]);

        $record = ServiceRecord::query()->sole();
        $this->assertSame($rifleman->getKey(), $record->user_id);
        $this->assertSame($evolution->getKey(), $record->evolution_id);
    }

    public function test_checking_in_produces_the_record_when_the_evolution_takes_no_report(): void
    {
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = Evolution::factory()->forUnits($this->platoon)->withoutReport()->createQuietly([
            'event_id' => $this->makeOneTimeEvent(now()->subMinutes(10))->getKey(),
            'record_type' => EvolutionRecordType::TRAINING,
        ]);

        EventAttendanceService::checkIn($evolution->event, $rifleman);

        $this->assertSame($rifleman->getKey(), TrainingRecord::query()->sole()->user_id);
    }

    #[DataProvider('otherAttendance')]
    public function test_marking_the_member_otherwise_removes_the_record(string $marked): void
    {
        Queue::fake();
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT, report: false);
        $event = $evolution->event;
        EventAttendanceService::recordAttendance($event, [$rifleman->getKey()]);

        EventAttendanceService::recordAttendance(
            $event,
            [],
            $marked === 'noShow' ? [$rifleman->getKey()] : [],
            excusedUserIds: $marked === 'excused' ? [$rifleman->getKey()] : [],
        );

        $this->assertSame(0, $this->derivedRecordCount($evolution));
    }

    public function test_attendance_alone_produces_nothing_when_the_evolution_takes_a_report(): void
    {
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT);

        EventAttendanceService::recordAttendance($evolution->event, [$rifleman->getKey()]);

        $this->assertSame(0, $this->derivedRecordCount($evolution));
    }

    public function test_the_record_is_locked_once_a_report_of_the_evolution_is_submitted(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = $this->evolution(EvolutionRecordType::COMBAT, 'Held the line.');
        DerivedRecordService::chooseRecord($evolution, EvolutionRecordType::SERVICE, 'Served at the range.');
        $this->submittedReport($evolution, $leader, []);

        DerivedRecordService::chooseRecord($evolution, EvolutionRecordType::TRAINING, 'Changed afterwards.');

        $this->assertTrue(DerivedRecordService::recordIsLocked($evolution));
        $this->assertSame(EvolutionRecordType::SERVICE, $evolution->refresh()->record_type);
        $this->assertSame('Served at the range.', $evolution->record_text);
    }

    protected function evolution(EvolutionRecordType $type, ?string $text = null, bool $report = true): Evolution
    {
        return Evolution::factory()
            ->forUnits($this->platoon)
            ->when(! $report, fn ($factory) => $factory->withoutReport())
            ->createQuietly(['record_type' => $type, 'record_text' => $text]);
    }

    /**
     * @param  array<int, RollState>  $roll
     */
    protected function submittedReport(Evolution $evolution, User $submitter, array $roll): AfterActionReport
    {
        $report = AfterActionReport::factory()
            ->for($evolution)
            ->forUnit($this->platoon)
            ->submitted($submitter)
            ->createQuietly(['author_id' => $submitter->getKey()]);

        collect($roll)->each(fn (RollState $state, int $userId): Model => $report->roll()->create([
            'user_id' => $userId,
            'state' => $state,
        ]));

        return $report;
    }

    protected function derivedRecordCount(Evolution $evolution): int
    {
        return DerivedRecordService::recordCount($evolution);
    }
}
