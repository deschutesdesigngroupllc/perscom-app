<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Exceptions\AfterActionReportException;
use App\Models\AfterActionReport;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\RollState;
use App\Models\EventRegistration;
use App\Models\Evolution;
use App\Models\ServiceRecord;
use App\Models\User;
use App\Services\AfterActionReportService;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class AfterActionReportReviewTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected User $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();

        $this->author = $this->member($this->platoon, $this->commander);
    }

    /**
     * @return Generator<string, array{string, bool}>
     */
    public static function reviewers(): Generator
    {
        yield 'the author' => ['author', false];
        yield 'another leader of the same unit' => ['unit leader', false];
        yield 'the leader of the parent unit' => ['parent leader', true];
        yield 'a leader further up the chain' => ['battalion leader', true];
        yield 'staff' => ['staff', true];
        yield 'the leader of an unrelated unit' => ['unrelated leader', false];
        yield 'a member on the roll' => ['member', false];
    }

    /**
     * @return Generator<string, array{AfterActionReportStatus, bool, bool}>
     */
    public static function states(): Generator
    {
        yield 'a draft' => [AfterActionReportStatus::DRAFT, false, false];
        yield 'a submitted report' => [AfterActionReportStatus::SUBMITTED, true, true];
        yield 'a reviewed report' => [AfterActionReportStatus::REVIEWED, false, true];
        yield 'a returned report' => [AfterActionReportStatus::RETURNED, false, false];
    }

    #[DataProvider('reviewers')]
    public function test_who_may_review_or_return_a_report(string $reviewer, bool $allowed): void
    {
        $report = $this->submitted();
        $user = $this->reviewer($reviewer);

        $this->assertSame($allowed, AfterActionReportService::canReview($user, $report));
        $this->assertSame($allowed, $user->can('review', $report));
        $this->assertSame($allowed, $user->can('returnForCorrection', $report));
    }

    public function test_the_member_who_submitted_the_report_cannot_review_it(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->submitted($companyLeader);

        $this->assertFalse(AfterActionReportService::canReview($companyLeader, $report));
    }

    public function test_a_report_for_the_whole_evolution_is_reviewed_from_above_any_participating_unit(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $battalionLeader = $this->member($this->battalion, $this->commander);
        $report = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->company, $this->otherCompany)->state([
                'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION,
            ]))
            ->submitted($this->author)
            ->createQuietly(['author_id' => $this->author->getKey()]);

        $this->assertFalse(AfterActionReportService::canReview($companyLeader, $report));
        $this->assertTrue(AfterActionReportService::canReview($battalionLeader, $report));
        $this->assertTrue(AfterActionReportService::canReview($this->staff(), $report));
    }

    public function test_reviewing_marks_the_report_reviewed_with_the_comment(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->submitted();

        $report = AfterActionReportService::review($companyLeader, $report, 'Good work on the range.');

        $this->assertSame(AfterActionReportStatus::REVIEWED, $report->status);
        $this->assertTrue($report->reviewedBy->is($companyLeader));
        $this->assertNotNull($report->reviewed_at);
        $this->assertSame('Good work on the range.', $report->review_comment);
    }

    public function test_reviewing_needs_no_comment(): void
    {
        $report = AfterActionReportService::review($this->staff(), $this->submitted());

        $this->assertSame(AfterActionReportStatus::REVIEWED, $report->status);
        $this->assertNull($report->review_comment);
    }

    public function test_a_member_who_may_not_review_is_refused(): void
    {
        $report = $this->submitted();

        $this->expectExceptionObject(AfterActionReportException::cannotReview());

        AfterActionReportService::review($this->author, $report);
    }

    #[DataProvider('states')]
    public function test_only_a_submitted_report_can_be_reviewed(AfterActionReportStatus $status, bool $reviews): void
    {
        $report = $this->inState($status);

        if (! $reviews) {
            $this->expectExceptionObject(AfterActionReportException::notAwaitingReview());
        }

        $report = AfterActionReportService::review($this->staff(), $report);

        $this->assertSame(AfterActionReportStatus::REVIEWED, $report->status);
    }

    #[DataProvider('states')]
    public function test_only_a_submitted_or_reviewed_report_can_be_returned(
        AfterActionReportStatus $status,
        bool $reviews,
        bool $returns,
    ): void {
        $report = $this->inState($status);

        if (! $returns) {
            $this->expectExceptionObject(AfterActionReportException::cannotBeReturned());
        }

        $report = AfterActionReportService::returnForCorrection($this->staff(), $report, 'The roll is wrong.');

        $this->assertSame(AfterActionReportStatus::RETURNED, $report->status);
    }

    public function test_returning_records_who_returned_it_and_why(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->submitted();

        $report = AfterActionReportService::returnForCorrection($companyLeader, $report, 'The roll is wrong.');

        $this->assertSame(AfterActionReportStatus::RETURNED, $report->status);
        $this->assertTrue($report->returnedBy->is($companyLeader));
        $this->assertNotNull($report->returned_at);
        $this->assertSame('The roll is wrong.', $report->review_comment);
    }

    public function test_returning_requires_a_reason(): void
    {
        $report = $this->submitted();

        $this->expectExceptionObject(AfterActionReportException::reasonRequired());

        AfterActionReportService::returnForCorrection($this->staff(), $report, '  ');
    }

    public function test_a_member_who_may_not_review_cannot_return_the_report(): void
    {
        $report = $this->submitted();

        $this->expectExceptionObject(AfterActionReportException::cannotReview());

        AfterActionReportService::returnForCorrection($this->author, $report, 'The roll is wrong.');
    }

    public function test_returning_a_report_keeps_the_attendance_and_records_it_committed(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'record_type' => EvolutionRecordType::SERVICE,
        ]);
        $report = AfterActionReportService::start($this->author, $evolution, $this->platoon);
        AfterActionReportService::save($report, [], [$this->author->getKey() => RollState::PRESENT]);
        AfterActionReportService::submit($this->author, $report);

        AfterActionReportService::returnForCorrection($this->staff(), $report, 'The summary is thin.');

        $this->assertSame(1, ServiceRecord::query()->where('evolution_id', $evolution->getKey())->count());
        $this->assertSame(
            EventRegistrationStatus::ATTENDED,
            EventRegistration::query()->where('user_id', $this->author->getKey())->sole()->status,
        );
    }

    public function test_a_returned_report_is_still_read_by_the_members_on_its_roll(): void
    {
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $report = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->withRoll($rifleman)
            ->returned()
            ->createQuietly(['author_id' => $this->author->getKey()]);

        $this->assertTrue(AfterActionReportService::canRead($rifleman, $report));
        $this->assertTrue(AfterActionReport::query()->readableBy($rifleman)->whereKey($report->getKey())->exists());
    }

    /**
     * Get a report for the platoon, written by the author and submitted.
     */
    protected function submitted(?User $submitter = null): AfterActionReport
    {
        return $this->inState(AfterActionReportStatus::SUBMITTED, $submitter);
    }

    protected function inState(AfterActionReportStatus $status, ?User $submitter = null): AfterActionReport
    {
        $factory = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->withRoll($this->author);

        $factory = match ($status) {
            AfterActionReportStatus::DRAFT => $factory,
            AfterActionReportStatus::SUBMITTED => $factory->submitted($submitter ?? $this->author),
            AfterActionReportStatus::REVIEWED => $factory->reviewed(),
            AfterActionReportStatus::RETURNED => $factory->returned(),
        };

        return $factory->createQuietly(['author_id' => $this->author->getKey()]);
    }

    protected function reviewer(string $reviewer): User
    {
        return match ($reviewer) {
            'author' => $this->author,
            'unit leader' => $this->member($this->platoon, $this->commander),
            'parent leader' => $this->member($this->company, $this->commander),
            'battalion leader' => $this->member($this->battalion, $this->commander),
            'unrelated leader' => $this->member($this->otherCompany, $this->commander),
            'staff' => $this->staff(),
            default => $this->member($this->platoon, $this->rifleman),
        };
    }
}
