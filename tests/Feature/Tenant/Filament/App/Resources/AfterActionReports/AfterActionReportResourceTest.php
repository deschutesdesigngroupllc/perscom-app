<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\AfterActionReports;

use App\Filament\App\Resources\AfterActionReports\Pages\ListAfterActionReports;
use App\Filament\App\Resources\AfterActionReports\Pages\ViewAfterActionReport;
use App\Filament\App\Resources\Evolutions\Actions\FileAfterActionReportAction;
use App\Filament\App\Resources\Evolutions\Pages\ViewEvolution;
use App\Models\AbsenceEscalation;
use App\Models\AfterActionReport;
use App\Models\CombatRecord;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\ServiceRecord;
use App\Models\User;
use App\Notifications\Tenant\AfterActionReportSubmitted;
use Generator;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class AfterActionReportResourceTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();
    }

    /**
     * @return Generator<string, array{string, bool, bool}>
     */
    public static function actors(): Generator
    {
        yield 'the leader of the unit' => ['unit leader', true, true];
        yield 'the leader of a parent unit' => ['parent leader', true, true];
        yield 'staff' => ['staff', true, true];
        yield 'a member on the roll' => ['member', true, false];
        yield 'the leader of an unrelated unit' => ['unrelated leader', false, false];
        yield 'a member of another unit' => ['outsider', false, false];
    }

    public function test_a_leader_files_and_submits_a_report_from_the_evolution_page(): void
    {
        Notification::fake();
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $guest = $this->member($this->otherCompany, $this->rifleman);
        $companyLeader = $this->member($this->company, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'objective' => 'Qualify every member on the service rifle.',
        ]);
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->mountAction('fileAfterActionReport')
            ->assertSchemaStateSet([
                'unit_id' => $this->platoon->getKey(),
                'objective' => 'Qualify every member on the service rifle.',
            ])
            ->fillForm([
                'summary' => 'Two relays fired before the weather closed the range.',
                'sustain' => 'Range safety briefs.',
                'improve' => 'Start an hour earlier.',
                'roll' => [
                    ['user_id' => $leader->getKey(), 'state' => RollState::PRESENT, 'expected' => true],
                    ['user_id' => $rifleman->getKey(), 'state' => RollState::EXCUSED, 'expected' => true],
                    ['user_id' => $guest->getKey(), 'state' => RollState::ABSENT, 'expected' => false],
                ],
            ])
            ->callAction('submitAfterActionReport')
            ->assertHasNoErrors()
            ->assertNotified('The After-Action Report has been submitted.');

        $report = AfterActionReport::query()->sole();
        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->status);
        $this->assertTrue($report->unit->is($this->platoon));
        $this->assertTrue($report->submittedBy->is($leader));
        $this->assertSame('Two relays fired before the weather closed the range.', $report->summary);
        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $evolution->event_id,
            'user_id' => $rifleman->getKey(),
            'status' => EventRegistrationStatus::EXCUSED->value,
        ]);
        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $evolution->event_id,
            'user_id' => $guest->getKey(),
            'status' => EventRegistrationStatus::NO_SHOW->value,
        ]);
        Notification::assertSentTo($companyLeader, AfterActionReportSubmitted::class);
    }

    public function test_a_saved_draft_is_resumed_from_the_evolution_page(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->callAction('fileAfterActionReport', ['summary' => 'The first relay has fired.'])
            ->assertHasNoErrors()
            ->assertNotified('The draft has been saved.');

        $this->assertSame(AfterActionReportStatus::DRAFT, AfterActionReport::query()->sole()->status);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->mountAction('fileAfterActionReport')
            ->assertSchemaStateSet(['summary' => 'The first relay has fired.']);
    }

    public function test_the_record_fields_pre_fill_from_the_evolution_and_are_saved_back_to_it(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'record_type' => EvolutionRecordType::TRAINING,
            'record_text' => '<p>Completed the live-fire range.</p>',
        ]);
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->mountAction('fileAfterActionReport')
            ->assertSchemaStateSet(['record_type' => EvolutionRecordType::TRAINING])
            ->assertFormFieldEnabled('record_type')
            ->fillForm(['record_type' => EvolutionRecordType::COMBAT])
            ->callMountedAction()
            ->assertHasNoErrors()
            ->assertNotified('The draft has been saved.');

        $this->assertSame(EvolutionRecordType::COMBAT, $evolution->refresh()->record_type);
        $this->assertStringContainsString('Completed the live-fire range.', $evolution->record_text);
    }

    public function test_the_record_fields_lock_once_another_unit_has_submitted(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon, $this->otherCompany)->createQuietly([
            'record_type' => EvolutionRecordType::SERVICE,
        ]);
        AfterActionReport::factory()
            ->for($evolution)
            ->forUnit($this->otherCompany)
            ->submitted($this->staff())
            ->createQuietly();
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->mountAction('fileAfterActionReport')
            ->assertSchemaStateSet(['record_type' => EvolutionRecordType::SERVICE])
            ->assertFormFieldDisabled('record_type')
            ->assertFormFieldDisabled('record_text')
            ->callMountedAction()
            ->assertHasNoErrors();

        $this->assertSame(EvolutionRecordType::SERVICE, $evolution->refresh()->record_type);
    }

    public function test_submitting_from_the_evolution_page_gives_present_members_the_chosen_record(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->mountAction('fileAfterActionReport')
            ->fillForm([
                'record_type' => EvolutionRecordType::SERVICE,
                'roll' => [
                    ['user_id' => $leader->getKey(), 'state' => RollState::PRESENT, 'expected' => true],
                ],
            ])
            ->callAction('submitAfterActionReport')
            ->assertHasNoErrors();

        $record = ServiceRecord::query()->sole();
        $this->assertSame($leader->getKey(), $record->user_id);
        $this->assertSame($evolution->getKey(), $record->evolution_id);
    }

    public function test_the_evolution_page_counts_the_records_it_produced(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'record_type' => EvolutionRecordType::COMBAT,
        ]);
        CombatRecord::factory()->count(2)->createQuietly(['evolution_id' => $evolution->getKey()]);
        CombatRecord::factory()->createQuietly();
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->assertSchemaStateSet(['records_created' => 2]);
    }

    #[DataProvider('actors')]
    public function test_filing_is_offered_to_those_who_may_act_for_the_unit(
        string $actor,
        bool $reads,
        bool $files,
    ): void {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($this->actor($actor, $this->member($this->platoon, $this->rifleman)));

        $this->assertSame($files, FileAfterActionReportAction::canFile($evolution));
    }

    public function test_filing_is_not_offered_once_the_report_is_submitted(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        AfterActionReport::factory()->for($evolution)->forUnit($this->platoon)->submitted($leader)->createQuietly();
        $this->actingAs($leader);

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->assertActionHidden('fileAfterActionReport');
    }

    public function test_filing_is_not_offered_when_the_evolution_takes_no_report(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->withoutReport()->createQuietly();
        $this->actingAs($this->staff());

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->assertActionHidden('fileAfterActionReport');
    }

    #[DataProvider('actors')]
    public function test_the_list_holds_only_the_reports_a_member_may_read(string $actor, bool $reads): void
    {
        $onRoll = $this->member($this->platoon, $this->rifleman);
        $report = $this->submittedReport($onRoll);
        $this->actingAs($this->actor($actor, $onRoll));

        $list = Livewire::test(ListAfterActionReports::class)->assertOk();

        $reads
            ? $list->assertCanSeeTableRecords([$report])
            : $list->assertCanNotSeeTableRecords([$report]);
    }

    #[DataProvider('actors')]
    public function test_a_report_opens_only_for_those_who_may_read_it(string $actor, bool $reads): void
    {
        $onRoll = $this->member($this->platoon, $this->rifleman);
        $report = $this->submittedReport($onRoll);
        $this->actingAs($this->actor($actor, $onRoll));

        $page = Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()]);

        $reads
            ? $page->assertOk()->assertSee('Two relays fired before the weather closed the range.')
            : $page->assertNotFound();
    }

    public function test_the_roll_marks_the_absence_that_brought_a_member_to_the_threshold(): void
    {
        $absent = $this->member($this->platoon, $this->rifleman);
        $alsoAbsent = $this->member($this->platoon, $this->rifleman);
        $report = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->submitted($this->member($this->platoon, $this->commander))
            ->withRoll($absent, RollState::ABSENT)
            ->withRoll($alsoAbsent, RollState::ABSENT)
            ->createQuietly();
        AbsenceEscalation::factory()->createQuietly([
            'user_id' => $absent->getKey(),
            'after_action_report_id' => $report->getKey(),
            'consecutive_absences' => 3,
        ]);
        $this->actingAs($this->staff());

        Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()])
            ->assertOk()
            ->assertSeeInOrder(['Follow-Up', '3 Consecutive Absences'])
            ->assertDontSee('0 Consecutive Absences');
    }

    public function test_a_draft_stays_out_of_the_list_of_a_member_on_its_roll(): void
    {
        $onRoll = $this->member($this->platoon, $this->rifleman);
        $draft = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->withRoll($onRoll)
            ->createQuietly();
        $this->actingAs($onRoll);

        Livewire::test(ListAfterActionReports::class)->assertCanNotSeeTableRecords([$draft]);
    }

    protected function submittedReport(User $onRoll): AfterActionReport
    {
        return AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->submitted()
            ->withRoll($onRoll)
            ->createQuietly(['summary' => 'Two relays fired before the weather closed the range.']);
    }

    protected function actor(string $actor, User $onRoll): User
    {
        return match ($actor) {
            'unit leader' => $this->member($this->platoon, $this->commander),
            'parent leader' => $this->member($this->company, $this->commander),
            'unrelated leader' => $this->member($this->otherCompany, $this->commander),
            'staff' => $this->staff(),
            'member' => $onRoll,
            default => $this->member($this->otherCompany, $this->rifleman),
        };
    }
}
