<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\AfterActionReports;

use App\Filament\App\Resources\AfterActionReports\Pages\ListAfterActionReports;
use App\Filament\App\Resources\AfterActionReports\Pages\ViewAfterActionReport;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportAmendment;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\User;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class AfterActionReportReviewTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected User $author;

    protected User $avery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();

        $this->author = $this->member($this->platoon, $this->commander);
        $this->avery = $this->member($this->platoon, $this->rifleman);
        $this->avery->update(['name' => 'Avery Stone']);
    }

    /**
     * @return Generator<string, array{string, bool, bool}>
     */
    public static function actors(): Generator
    {
        yield 'the author' => ['author', false, true];
        yield 'the leader of the parent unit' => ['parent leader', true, true];
        yield 'staff' => ['staff', true, true];
        yield 'a member on the roll' => ['member', false, false];
    }

    /**
     * @return Generator<string, array{AfterActionReportStatus, bool, bool, bool}>
     */
    public static function states(): Generator
    {
        yield 'a draft' => [AfterActionReportStatus::DRAFT, false, false, false];
        yield 'a submitted report' => [AfterActionReportStatus::SUBMITTED, true, true, true];
        yield 'a reviewed report' => [AfterActionReportStatus::REVIEWED, false, true, true];
        yield 'a returned report' => [AfterActionReportStatus::RETURNED, false, false, true];
    }

    #[DataProvider('actors')]
    public function test_the_actions_are_offered_by_role(string $actor, bool $reviews, bool $amends): void
    {
        $report = $this->report(AfterActionReportStatus::SUBMITTED);
        $this->actingAs($this->actor($actor));

        $page = Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()]);

        $reviews
            ? $page->assertActionVisible('markReviewed')->assertActionVisible('returnForCorrection')
            : $page->assertActionHidden('markReviewed')->assertActionHidden('returnForCorrection');
        $amends ? $page->assertActionVisible('amendReport') : $page->assertActionHidden('amendReport');
    }

    #[DataProvider('states')]
    public function test_the_actions_are_offered_by_state(
        AfterActionReportStatus $status,
        bool $reviews,
        bool $returns,
        bool $amends,
    ): void {
        $report = $this->report($status);
        $this->actingAs($this->staff());

        $page = Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()]);

        $reviews ? $page->assertActionVisible('markReviewed') : $page->assertActionHidden('markReviewed');
        $returns
            ? $page->assertActionVisible('returnForCorrection')
            : $page->assertActionHidden('returnForCorrection');
        $amends ? $page->assertActionVisible('amendReport') : $page->assertActionHidden('amendReport');
    }

    public function test_a_leader_above_the_unit_marks_the_report_reviewed(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->report(AfterActionReportStatus::SUBMITTED);
        $this->actingAs($companyLeader);

        Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()])
            ->callAction('markReviewed', ['comment' => 'Good work on the range.'])
            ->assertHasNoErrors()
            ->assertNotified('The After-Action Report has been marked reviewed.')
            ->assertSee('Good work on the range.');

        $report->refresh();
        $this->assertSame(AfterActionReportStatus::REVIEWED, $report->status);
        $this->assertTrue($report->reviewedBy->is($companyLeader));
    }

    public function test_returning_a_report_requires_a_reason(): void
    {
        $report = $this->report(AfterActionReportStatus::SUBMITTED);
        $this->actingAs($this->staff());

        Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()])
            ->callAction('returnForCorrection', ['reason' => null])
            ->assertHasFormErrors(['reason' => 'required']);

        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->refresh()->status);
    }

    public function test_a_leader_above_the_unit_returns_the_report_for_correction(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->report(AfterActionReportStatus::SUBMITTED);
        $this->actingAs($companyLeader);

        Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()])
            ->callAction('returnForCorrection', ['reason' => 'Avery was there.'])
            ->assertHasNoErrors()
            ->assertNotified('The After-Action Report has been returned for correction.')
            ->assertSee('Avery was there.');

        $report->refresh();
        $this->assertSame(AfterActionReportStatus::RETURNED, $report->status);
        $this->assertTrue($report->returnedBy->is($companyLeader));
    }

    public function test_the_author_amends_a_returned_report_and_the_change_is_listed(): void
    {
        $report = $this->report(AfterActionReportStatus::RETURNED);
        $this->actingAs($this->author);

        Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()])
            ->mountAction('amendReport')
            ->assertSchemaStateSet(['summary' => 'As submitted.'])
            ->fillForm([
                'summary' => 'Corrected.',
                'roll' => [
                    ['user_id' => $this->author->getKey(), 'state' => RollState::PRESENT, 'expected' => true],
                    ['user_id' => $this->avery->getKey(), 'state' => RollState::PRESENT, 'expected' => true],
                ],
            ])
            ->callMountedAction()
            ->assertHasNoErrors()
            ->assertNotified('The After-Action Report has been amended.')
            ->assertSee('Marked Avery Stone Present (was Absent)')
            ->assertSee('Updated Summary');

        $report->refresh();
        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->status);
        $this->assertSame('Corrected.', $report->summary);
        $this->assertTrue(AfterActionReportAmendment::query()->sole()->user->is($this->author));
        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $report->evolution->event_id,
            'user_id' => $this->avery->getKey(),
            'status' => EventRegistrationStatus::ATTENDED->value,
        ]);
    }

    public function test_an_amended_roll_must_stay_fully_marked(): void
    {
        $report = $this->report(AfterActionReportStatus::SUBMITTED);
        $this->actingAs($this->author);

        Livewire::test(ViewAfterActionReport::class, ['record' => $report->getKey()])
            ->mountAction('amendReport')
            ->fillForm([
                'roll' => [
                    ['user_id' => $this->author->getKey(), 'state' => RollState::PRESENT, 'expected' => true],
                    ['user_id' => $this->avery->getKey(), 'state' => null, 'expected' => true],
                ],
            ])
            ->callMountedAction()
            ->assertHasFormErrors();

        $this->assertSame(0, AfterActionReportAmendment::query()->count());
    }

    public function test_the_list_filters_reports_by_status(): void
    {
        $submitted = $this->report(AfterActionReportStatus::SUBMITTED);
        $returned = $this->report(AfterActionReportStatus::RETURNED);
        $this->actingAs($this->staff());

        Livewire::test(ListAfterActionReports::class)
            ->filterTable('status', AfterActionReportStatus::RETURNED->value)
            ->assertCanSeeTableRecords([$returned])
            ->assertCanNotSeeTableRecords([$submitted]);
    }

    protected function report(AfterActionReportStatus $status): AfterActionReport
    {
        $factory = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->withRoll($this->author)
            ->withRoll($this->avery, RollState::ABSENT);

        $factory = match ($status) {
            AfterActionReportStatus::DRAFT => $factory,
            AfterActionReportStatus::SUBMITTED => $factory->submitted($this->author),
            AfterActionReportStatus::REVIEWED => $factory->reviewed(),
            AfterActionReportStatus::RETURNED => $factory->returned(),
        };

        return $factory->createQuietly(['author_id' => $this->author->getKey(), 'summary' => 'As submitted.']);
    }

    protected function actor(string $actor): User
    {
        return match ($actor) {
            'author' => $this->author,
            'parent leader' => $this->member($this->company, $this->commander),
            'staff' => $this->staff(),
            default => $this->avery,
        };
    }
}
