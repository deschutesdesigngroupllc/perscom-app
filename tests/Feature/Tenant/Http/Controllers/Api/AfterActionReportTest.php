<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Http\Controllers\Api\AfterActionReports\AfterActionReportsController;
use App\Models\AfterActionReport;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\User;
use Database\Factories\AfterActionReportFactory;
use Generator;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Traits\BuildsChainOfCommand;

use function sprintf;

class AfterActionReportTest extends ApiResourceTestCase
{
    use BuildsChainOfCommand;

    protected ?User $staffMember = null;

    protected ?Evolution $evolution = null;

    /**
     * @return Generator<string, array{string}>
     */
    public static function reviewEndpoints(): Generator
    {
        yield 'review' => ['review'];
        yield 'return' => ['return'];
    }

    public function beforeAssertDatabaseHas(array &$data): void
    {
        Arr::forget($data, ['roll']);
    }

    public function endpoint(): string
    {
        return 'after-action-reports';
    }

    public function controller(): string
    {
        return AfterActionReportsController::class;
    }

    public function model(): string
    {
        return AfterActionReport::class;
    }

    /**
     * @return Factory<AfterActionReport>
     */
    public function factory(): Factory
    {
        return AfterActionReport::factory();
    }

    /**
     * @return string[]
     */
    public function scopes(): array
    {
        return [
            'index' => 'view:afteractionreport',
            'show' => 'view:afteractionreport',
            'store' => 'create:afteractionreport',
            'update' => 'update:afteractionreport',
            'delete' => 'delete:afteractionreport',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function storeData(): array
    {
        $this->chain();
        $this->evolution ??= Evolution::factory()->forUnits($this->platoon)->createQuietly();

        return [
            'evolution_id' => $this->evolution->getKey(),
            'unit_id' => $this->platoon->getKey(),
            'summary' => 'Two relays fired before the weather closed the range.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateData(): array
    {
        return [
            'summary' => 'Two relays fired before the weather closed the range.',
            'sustain' => 'Range safety briefs.',
            'improve' => 'Start an hour earlier.',
        ];
    }

    public function test_starting_a_report_pre_fills_its_objective_and_roll(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'objective' => 'Qualify every member on the service rifle.',
        ]);

        $response = $this->withToken($this->apiKey('create:afteractionreport', $leader))
            ->postJson('/after-action-reports?include=roll,unit,evolution,author', [
                'evolution_id' => $evolution->getKey(),
                'unit_id' => $this->platoon->getKey(),
                'roll' => [['user_id' => $rifleman->getKey(), 'state' => RollState::EXCUSED->value]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', AfterActionReportStatus::DRAFT->value)
            ->assertJsonPath('data.objective', 'Qualify every member on the service rifle.')
            ->assertJsonPath('data.unit.id', $this->platoon->getKey())
            ->assertJsonPath('data.evolution.id', $evolution->getKey())
            ->assertJsonPath('data.author.id', $leader->getKey())
            ->assertJsonCount(2, 'data.roll');

        $this->assertDatabaseHas('after_action_report_rolls', [
            'after_action_report_id' => $response->json('data.id'),
            'user_id' => $rifleman->getKey(),
            'state' => RollState::EXCUSED->value,
        ]);
        $this->assertDatabaseHas('after_action_report_rolls', [
            'after_action_report_id' => $response->json('data.id'),
            'user_id' => $leader->getKey(),
            'state' => null,
        ]);
    }

    public function test_a_key_is_refused_a_unit_its_member_cannot_file_for(): void
    {
        $this->chain();
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $unrelated = $this->member($this->otherCompany, $this->commander);

        $this->withToken($this->apiKey('create:afteractionreport', $unrelated))
            ->postJson('/after-action-reports', [
                'evolution_id' => $evolution->getKey(),
                'unit_id' => $this->platoon->getKey(),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.type', 'AfterActionReportException');

        $this->assertDatabaseMissing('after_action_reports', ['evolution_id' => $evolution->getKey()]);
    }

    public function test_an_unknown_roll_state_is_rejected(): void
    {
        $this->withToken($this->apiKey('update:afteractionreport'))
            ->patchJson(sprintf('/after-action-reports/%s', $this->factory->getKey()), [
                'roll' => [['user_id' => $this->user->getKey(), 'state' => 'late']],
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => ['roll.0.state']]]);
    }

    public function test_the_list_holds_the_submitted_reports_whose_roll_names_the_member_of_the_key(): void
    {
        $this->chain();
        $onRoll = $this->member($this->platoon, $this->rifleman);
        $submitted = $this->reportFor($onRoll)->submitted()->createQuietly();
        $this->reportFor($onRoll)->createQuietly();

        $this->withToken($this->apiKey('view:afteractionreport', $onRoll))
            ->getJson('/after-action-reports')
            ->assertSuccessful()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $submitted->getKey());
    }

    public function test_the_list_leaves_out_reports_the_member_of_the_key_may_not_read(): void
    {
        $this->chain();
        $this->reportFor($this->member($this->platoon, $this->rifleman))->submitted()->createQuietly();
        $outsider = $this->member($this->otherCompany, $this->rifleman);

        $this->withToken($this->apiKey('view:afteractionreport', $outsider))
            ->getJson('/after-action-reports')
            ->assertSuccessful()
            ->assertJsonCount(0, 'data');
    }

    public function test_a_report_the_member_of_the_key_may_not_read_is_not_found(): void
    {
        $this->chain();
        $outsider = $this->member($this->otherCompany, $this->rifleman);

        $this->withToken($this->apiKey('view:afteractionreport', $outsider))
            ->getJson(sprintf('/after-action-reports/%s', $this->factory->getKey()))
            ->assertNotFound();
    }

    public function test_a_leader_submits_a_report(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $absent = $this->member($this->platoon, $this->rifleman);
        $report = $this->reportFor($leader)->withRoll($absent, RollState::ABSENT)->createQuietly();

        $this->withToken($this->apiKey('update:afteractionreport', $leader))
            ->postJson(sprintf('/after-action-reports/%s/submit?include=roll', $report->getKey()))
            ->assertSuccessful()
            ->assertJsonPath('data.status', AfterActionReportStatus::SUBMITTED->value)
            ->assertJsonPath('data.submitted_by_id', $leader->getKey())
            ->assertJsonCount(2, 'data.roll');

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $report->evolution->event_id,
            'user_id' => $absent->getKey(),
            'status' => EventRegistrationStatus::NO_SHOW->value,
        ]);
    }

    public function test_a_report_cannot_be_submitted_without_the_update_scope(): void
    {
        $this->withToken($this->apiKey('view:afteractionreport'))
            ->postJson(sprintf('/after-action-reports/%s/submit', $this->factory->getKey()))
            ->assertForbidden();

        $this->assertDatabaseHas('after_action_reports', [
            'id' => $this->factory->getKey(),
            'status' => AfterActionReportStatus::DRAFT->value,
        ]);
    }

    public function test_a_member_who_cannot_act_for_the_unit_cannot_submit_its_report(): void
    {
        $this->chain();
        $author = $this->member($this->platoon, $this->rifleman);
        $report = $this->reportFor($author)->createQuietly(['author_id' => $author->getKey()]);

        $this->withToken($this->apiKey('update:afteractionreport', $author))
            ->postJson(sprintf('/after-action-reports/%s/submit', $report->getKey()))
            ->assertForbidden();

        $this->assertSame(AfterActionReportStatus::DRAFT, $report->refresh()->status);
    }

    public function test_a_report_with_an_unfinished_roll_cannot_be_submitted(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $report = $this->reportFor($leader, null)->createQuietly();

        $this->withToken($this->apiKey('update:afteractionreport', $leader))
            ->postJson(sprintf('/after-action-reports/%s/submit', $report->getKey()))
            ->assertUnprocessable()
            ->assertJsonPath('error.type', 'AfterActionReportException');
    }

    public function test_updating_a_draft_marks_its_roll(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $report = $this->reportFor($leader, null)->createQuietly();

        $this->withToken($this->apiKey('update:afteractionreport', $leader))
            ->patchJson(sprintf('/after-action-reports/%s', $report->getKey()), [
                'roll' => [['user_id' => $leader->getKey(), 'state' => RollState::EXCUSED->value]],
            ])
            ->assertSuccessful()
            ->assertJsonPath('data.status', AfterActionReportStatus::DRAFT->value);

        $this->assertDatabaseHas('after_action_report_rolls', [
            'after_action_report_id' => $report->getKey(),
            'user_id' => $leader->getKey(),
            'state' => RollState::EXCUSED->value,
        ]);
    }

    public function test_changing_a_submitted_report_amends_it(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $rifleman = $this->member($this->platoon, $this->rifleman);
        $report = $this->reportFor($rifleman, RollState::ABSENT)->submitted($leader)->createQuietly([
            'summary' => 'As submitted.',
        ]);

        $this->withToken($this->apiKey('update:afteractionreport', $leader))
            ->patchJson(sprintf('/after-action-reports/%s?include=amendments,roll', $report->getKey()), [
                'summary' => 'Corrected.',
                'roll' => [['user_id' => $rifleman->getKey(), 'state' => RollState::PRESENT->value]],
            ])
            ->assertSuccessful()
            ->assertJsonPath('data.summary', 'Corrected.')
            ->assertJsonPath('data.status', AfterActionReportStatus::SUBMITTED->value)
            ->assertJsonCount(1, 'data.amendments')
            ->assertJsonPath('data.amendments.0.user_id', $leader->getKey())
            ->assertJsonPath('data.amendments.0.changeset.sections', ['summary']);

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $report->evolution->event_id,
            'user_id' => $rifleman->getKey(),
            'status' => EventRegistrationStatus::ATTENDED->value,
        ]);
    }

    public function test_amending_a_returned_report_submits_it_again(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $report = $this->reportFor($leader)->returned()->createQuietly();

        $this->withToken($this->apiKey('update:afteractionreport', $leader))
            ->patchJson(sprintf('/after-action-reports/%s', $report->getKey()), ['summary' => 'Corrected.'])
            ->assertSuccessful()
            ->assertJsonPath('data.status', AfterActionReportStatus::SUBMITTED->value);
    }

    public function test_a_member_who_cannot_act_for_the_unit_cannot_amend_its_report(): void
    {
        $this->chain();
        $author = $this->member($this->platoon, $this->rifleman);
        $report = $this->reportFor($author)->submitted()->createQuietly([
            'author_id' => $author->getKey(),
            'summary' => 'As submitted.',
        ]);

        $this->withToken($this->apiKey('update:afteractionreport', $author))
            ->patchJson(sprintf('/after-action-reports/%s', $report->getKey()), ['summary' => 'Changed.'])
            ->assertForbidden();

        $this->assertSame('As submitted.', $report->refresh()->summary);
    }

    public function test_an_amended_roll_must_stay_fully_marked(): void
    {
        $this->chain();
        $leader = $this->member($this->platoon, $this->commander);
        $report = $this->reportFor($leader)->submitted($leader)->createQuietly();

        $this->withToken($this->apiKey('update:afteractionreport', $leader))
            ->patchJson(sprintf('/after-action-reports/%s', $report->getKey()), [
                'roll' => [['user_id' => $leader->getKey(), 'state' => null]],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.type', 'AfterActionReportException');
    }

    public function test_a_leader_above_the_unit_reviews_a_report(): void
    {
        $this->chain();
        $author = $this->member($this->platoon, $this->commander);
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->reportFor($author)->submitted($author)->createQuietly(['author_id' => $author->getKey()]);

        $this->withToken($this->apiKey('update:afteractionreport', $companyLeader))
            ->postJson(
                sprintf('/after-action-reports/%s/review?include=reviewedBy', $report->getKey()),
                ['comment' => 'Good work on the range.'],
            )
            ->assertSuccessful()
            ->assertJsonPath('data.status', AfterActionReportStatus::REVIEWED->value)
            ->assertJsonPath('data.review_comment', 'Good work on the range.')
            ->assertJsonPath('data.reviewed_by_id', $companyLeader->getKey())
            ->assertJsonPath('data.reviewed_by.id', $companyLeader->getKey());
    }

    public function test_a_leader_above_the_unit_returns_a_report_for_correction(): void
    {
        $this->chain();
        $author = $this->member($this->platoon, $this->commander);
        $companyLeader = $this->member($this->company, $this->commander);
        $report = $this->reportFor($author)->submitted($author)->createQuietly(['author_id' => $author->getKey()]);

        $this->withToken($this->apiKey('update:afteractionreport', $companyLeader))
            ->postJson(
                sprintf('/after-action-reports/%s/return', $report->getKey()),
                ['reason' => 'The roll is missing a member.'],
            )
            ->assertSuccessful()
            ->assertJsonPath('data.status', AfterActionReportStatus::RETURNED->value)
            ->assertJsonPath('data.review_comment', 'The roll is missing a member.')
            ->assertJsonPath('data.returned_by_id', $companyLeader->getKey());
    }

    public function test_returning_a_report_needs_a_reason(): void
    {
        $report = AfterActionReport::factory()->submitted()->createQuietly();

        $this->withToken($this->apiKey('update:afteractionreport'))
            ->postJson(sprintf('/after-action-reports/%s/return', $report->getKey()))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => ['reason']]]);

        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->refresh()->status);
    }

    #[DataProvider('reviewEndpoints')]
    public function test_a_report_cannot_be_reviewed_or_returned_without_the_update_scope(string $endpoint): void
    {
        $report = AfterActionReport::factory()->submitted()->createQuietly();

        $this->withToken($this->apiKey('view:afteractionreport'))
            ->postJson(sprintf('/after-action-reports/%s/%s', $report->getKey(), $endpoint), ['reason' => 'Why.'])
            ->assertForbidden();

        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->refresh()->status);
    }

    #[DataProvider('reviewEndpoints')]
    public function test_the_author_cannot_review_or_return_their_own_report(string $endpoint): void
    {
        $this->chain();
        $author = $this->member($this->platoon, $this->commander);
        $report = $this->reportFor($author)->submitted($author)->createQuietly(['author_id' => $author->getKey()]);

        $this->withToken($this->apiKey('update:afteractionreport', $author))
            ->postJson(sprintf('/after-action-reports/%s/%s', $report->getKey(), $endpoint), ['reason' => 'Why.'])
            ->assertForbidden();

        $this->assertSame(AfterActionReportStatus::SUBMITTED, $report->refresh()->status);
    }

    #[DataProvider('reviewEndpoints')]
    public function test_a_draft_cannot_be_reviewed_or_returned(string $endpoint): void
    {
        $this->withToken($this->apiKey('update:afteractionreport'))
            ->postJson(
                sprintf('/after-action-reports/%s/%s', $this->factory->getKey(), $endpoint),
                ['reason' => 'Why.'],
            )
            ->assertUnprocessable()
            ->assertJsonPath('error.type', 'AfterActionReportException');
    }

    protected function apiKey(array|string $scopes = ['view:user'], ?User $user = null): string
    {
        return parent::apiKey($scopes, $user ?? ($this->staffMember ??= $this->staff()));
    }

    /**
     * Build the units once, for the tests that need a chain of command.
     */
    protected function chain(): void
    {
        if (! isset($this->platoon)) {
            $this->buildChainOfCommand();
        }
    }

    /**
     * Get a draft for the platoon with the member on its roll.
     */
    protected function reportFor(
        User $onRoll,
        ?RollState $state = RollState::PRESENT,
    ): AfterActionReportFactory {
        return AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->withRoll($onRoll, $state);
    }
}
