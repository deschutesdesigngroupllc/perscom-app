<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Events\Automations\ScheduledTriggerFired;
use App\Models\AbsenceEscalation;
use App\Models\AfterActionReport;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\RollState;
use App\Models\Enums\WebhookEvent;
use App\Models\Event;
use App\Models\EventOccurrence;
use App\Models\Evolution;
use App\Models\Status;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\Tenant\ConsecutiveAbsencesReached;
use App\Notifications\Tenant\MemberMarkedAbsent;
use App\Services\AbsenceFollowUpService;
use App\Services\AfterActionReportService;
use App\Settings\AbsenceSettings;
use Generator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event as EventDispatcher;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\WebhookServer\CallWebhookJob;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

use function sprintf;

class AbsenceFollowUpServiceTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected User $leader;

    protected User $avery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Date::parse('2027-03-01 12:00:00'));
        $this->buildChainOfCommand();

        $this->leader = $this->member($this->platoon, $this->commander);
        $this->avery = $this->member($this->platoon, $this->rifleman);
        $this->avery->update(['name' => 'Avery Stone']);
    }

    /**
     * @return Generator<string, array{list<RollState>, int}>
     */
    public static function rolls(): Generator
    {
        yield 'no reports' => [[], 0];
        yield 'absent every time' => [[RollState::ABSENT, RollState::ABSENT, RollState::ABSENT], 3];
        yield 'present most recently' => [[RollState::ABSENT, RollState::ABSENT, RollState::PRESENT], 0];
        yield 'present resets the count' => [[RollState::ABSENT, RollState::PRESENT, RollState::ABSENT], 1];
        yield 'excused does not count' => [[RollState::ABSENT, RollState::EXCUSED], 1];
        yield 'excused does not reset' => [[RollState::ABSENT, RollState::EXCUSED, RollState::ABSENT], 2];
        yield 'excused every time' => [[RollState::EXCUSED, RollState::EXCUSED], 0];
    }

    /**
     * @return Generator<string, array{AfterActionReportStatus, int}>
     */
    public static function statuses(): Generator
    {
        yield 'a draft is ignored' => [AfterActionReportStatus::DRAFT, 0];
        yield 'a submitted report counts' => [AfterActionReportStatus::SUBMITTED, 1];
        yield 'a reviewed report counts' => [AfterActionReportStatus::REVIEWED, 1];
        yield 'a returned report counts' => [AfterActionReportStatus::RETURNED, 1];
    }

    /**
     * @param  list<RollState>  $states  the member's state at each weekly evolution, oldest first
     */
    #[DataProvider('rolls')]
    public function test_it_counts_the_most_recent_consecutive_absences(array $states, int $expected): void
    {
        collect($states)->each(fn (RollState $state, int $week): AfterActionReport => $this->report(
            sprintf('2027-01-%02d 20:00:00', 4 + ($week * 7)),
            $state,
        ));

        $this->assertSame($expected, AbsenceFollowUpService::consecutiveAbsences($this->avery));
    }

    #[DataProvider('statuses')]
    public function test_it_counts_only_reports_that_were_submitted(
        AfterActionReportStatus $status,
        int $expected,
    ): void {
        $this->report('2027-01-04 20:00:00', RollState::ABSENT)->update(['status' => $status]);

        $this->assertSame($expected, AbsenceFollowUpService::consecutiveAbsences($this->avery));
    }

    public function test_it_ignores_a_cancelled_evolution(): void
    {
        $this->report('2027-01-04 20:00:00', RollState::ABSENT);
        $cancelled = $this->report('2027-01-11 20:00:00', RollState::ABSENT);
        $occurrence = EventOccurrence::factory()->cancelled()->createQuietly([
            'event_id' => $cancelled->evolution->event_id,
            'starts' => Date::parse('2027-01-11 20:00:00'),
        ]);
        $cancelled->evolution->update(['event_occurrence_id' => $occurrence->getKey()]);

        $this->assertSame(1, AbsenceFollowUpService::consecutiveAbsences($this->avery));
    }

    public function test_it_orders_by_when_the_evolution_was_held_not_when_the_report_was_filed(): void
    {
        $this->travelTo(Date::parse('2027-02-01 12:00:00'));
        $this->report('2027-01-25 20:00:00', RollState::PRESENT);

        $this->travelTo(Date::parse('2027-02-08 12:00:00'));
        $this->report('2027-01-11 20:00:00', RollState::ABSENT);
        $this->report('2027-01-18 20:00:00', RollState::ABSENT);

        $this->assertSame(0, AbsenceFollowUpService::consecutiveAbsences($this->avery));
    }

    public function test_a_member_marked_absent_is_told_when_the_setting_is_on(): void
    {
        Notification::fake();
        $this->settings(['notify_absent_member' => true]);
        $blake = $this->member($this->platoon, $this->rifleman);
        $report = $this->report('2027-01-04 20:00:00', RollState::ABSENT, [
            $blake->getKey() => RollState::EXCUSED,
            $this->leader->getKey() => RollState::PRESENT,
        ]);

        AbsenceFollowUpService::followUp($report);

        Notification::assertSentToTimes($this->avery, MemberMarkedAbsent::class, 1);
        Notification::assertNotSentTo($blake, MemberMarkedAbsent::class);
        Notification::assertNotSentTo($this->leader, MemberMarkedAbsent::class);
    }

    public function test_a_member_marked_absent_is_not_told_by_default(): void
    {
        Notification::fake();

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));

        Notification::assertNothingSent();
    }

    public function test_marking_a_member_absent_fires_the_trigger_whatever_the_settings(): void
    {
        EventDispatcher::fake([ScheduledTriggerFired::class]);
        $report = $this->report('2027-01-04 20:00:00', RollState::ABSENT);

        AbsenceFollowUpService::followUp($report);

        EventDispatcher::assertDispatchedTimes(ScheduledTriggerFired::class, 1);
        EventDispatcher::assertDispatched(
            ScheduledTriggerFired::class,
            fn (ScheduledTriggerFired $event): bool => $event->getSubject()->is($this->avery)
                && $event->getTriggerType() === AutomationTrigger::USER_ABSENT->value
                && $event->getAdditionalContext()['after_action_report_id'] === $report->getKey()
                && $event->getAdditionalContext()['consecutive_absences'] === 1,
        );
    }

    public function test_marking_a_member_absent_sends_the_webhook(): void
    {
        Queue::fake();
        Webhook::factory()->state(['events' => [WebhookEvent::USER_ABSENT]])->create();

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));

        Queue::assertPushed(
            CallWebhookJob::class,
            fn (CallWebhookJob $job): bool => $job->payload['event'] === WebhookEvent::USER_ABSENT->value
                && $job->payload['data']['id'] === $this->avery->getKey()
                && $job->payload['data']['consecutive_absences'] === 1,
        );
    }

    public function test_a_member_already_absent_is_not_followed_up_again_by_an_amendment(): void
    {
        Notification::fake();
        EventDispatcher::fake([ScheduledTriggerFired::class]);
        $this->settings(['notify_absent_member' => true]);
        $report = $this->report('2027-01-04 20:00:00', RollState::ABSENT);

        AbsenceFollowUpService::followUp($report, collect([$this->avery->getKey() => RollState::ABSENT]));

        Notification::assertNothingSent();
        EventDispatcher::assertNotDispatched(ScheduledTriggerFired::class);
    }

    public function test_reaching_the_threshold_escalates_once_for_the_streak(): void
    {
        EventDispatcher::fake([ScheduledTriggerFired::class]);
        $this->settings(['consecutive_absence_threshold' => 2]);

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));
        $second = $this->report('2027-01-11 20:00:00', RollState::ABSENT);
        AbsenceFollowUpService::followUp($second);
        AbsenceFollowUpService::followUp($this->report('2027-01-18 20:00:00', RollState::ABSENT));

        $escalation = AbsenceEscalation::query()->sole();
        $this->assertTrue($escalation->user->is($this->avery));
        $this->assertTrue($escalation->report->is($second));
        $this->assertSame(2, $escalation->consecutive_absences);
        $this->assertCount(1, EventDispatcher::dispatched(
            ScheduledTriggerFired::class,
            fn (ScheduledTriggerFired $event): bool => $event->getTriggerType()
                === AutomationTrigger::USER_CONSECUTIVE_ABSENCES->value
                && $event->getSubject()->is($this->avery)
                && $event->getAdditionalContext()['consecutive_absences'] === 2,
        ));
    }

    public function test_a_new_streak_escalates_again_after_the_member_was_present(): void
    {
        $this->settings(['consecutive_absence_threshold' => 2]);

        collect([RollState::ABSENT, RollState::ABSENT, RollState::PRESENT, RollState::ABSENT, RollState::ABSENT])
            ->each(fn (RollState $state, int $week) => AbsenceFollowUpService::followUp($this->report(
                sprintf('2027-01-%02d 20:00:00', 1 + ($week * 7)),
                $state,
            )));

        $this->assertSame(2, AbsenceEscalation::query()->where('user_id', $this->avery->getKey())->count());
    }

    public function test_reaching_the_threshold_sends_the_webhook(): void
    {
        Queue::fake();
        $this->settings(['consecutive_absence_threshold' => 1]);
        Webhook::factory()->state(['events' => [WebhookEvent::USER_CONSECUTIVE_ABSENCES]])->create();

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));

        Queue::assertPushed(
            CallWebhookJob::class,
            fn (CallWebhookJob $job): bool => $job->payload['event']
                === WebhookEvent::USER_CONSECUTIVE_ABSENCES->value
                && $job->payload['data']['id'] === $this->avery->getKey(),
        );
    }

    public function test_nothing_escalates_without_a_threshold(): void
    {
        Notification::fake();
        $this->settings(['status_id' => Status::factory()->createQuietly()->getKey()]);
        $status = $this->avery->status_id;

        collect(['2027-01-04', '2027-01-11', '2027-01-18'])->each(
            fn (string $date) => AbsenceFollowUpService::followUp($this->report($date.' 20:00:00', RollState::ABSENT)),
        );

        $this->assertSame(0, AbsenceEscalation::query()->count());
        $this->assertSame($status, $this->avery->refresh()->status_id);
        Notification::assertNothingSent();
    }

    public function test_the_leaders_of_the_members_unit_are_told_and_the_member_is_not(): void
    {
        Notification::fake();
        $this->settings(['consecutive_absence_threshold' => 1]);
        $companyLeader = $this->member($this->company, $this->commander);

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));

        Notification::assertSentToTimes($this->leader, ConsecutiveAbsencesReached::class, 1);
        Notification::assertNotSentTo($companyLeader, ConsecutiveAbsencesReached::class);
        Notification::assertNotSentTo($this->avery, ConsecutiveAbsencesReached::class);
    }

    public function test_an_absent_leader_is_reported_to_the_leaders_above_them(): void
    {
        Notification::fake();
        $this->settings(['consecutive_absence_threshold' => 1]);
        $battalionLeader = $this->member($this->battalion, $this->commander);
        $report = $this->report('2027-01-04 20:00:00', RollState::PRESENT, [
            $this->leader->getKey() => RollState::ABSENT,
        ]);

        AbsenceFollowUpService::followUp($report);

        Notification::assertSentTo($battalionLeader, ConsecutiveAbsencesReached::class);
        Notification::assertNotSentTo($this->leader, ConsecutiveAbsencesReached::class);
    }

    public function test_staff_are_told_when_no_unit_above_the_member_has_a_leader(): void
    {
        Notification::fake();
        $this->settings(['consecutive_absence_threshold' => 1]);
        $staff = $this->staff();
        $this->leader->update(['position_id' => $this->rifleman->getKey()]);

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));

        Notification::assertSentTo($staff, ConsecutiveAbsencesReached::class);
    }

    public function test_leadership_is_not_told_when_the_setting_is_off(): void
    {
        Notification::fake();
        $this->settings(['consecutive_absence_threshold' => 1, 'notify_leadership' => false]);

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));

        Notification::assertNothingSent();
        $this->assertSame(1, AbsenceEscalation::query()->count());
    }

    public function test_the_configured_status_is_applied_with_its_reason_in_the_members_history(): void
    {
        $active = Status::factory()->createQuietly(['name' => 'Active']);
        $awol = Status::factory()->createQuietly(['name' => 'AWOL']);
        $this->avery->update(['status_id' => $active->getKey()]);
        $this->settings(['consecutive_absence_threshold' => 2, 'status_id' => $awol->getKey()]);

        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));
        AbsenceFollowUpService::followUp($this->report('2027-01-11 20:00:00', RollState::ABSENT));

        $this->assertSame($awol->getKey(), $this->avery->refresh()->status_id);
        $this->assertDatabaseHas('model_has_statuses', [
            'model_type' => $this->avery->getMorphClass(),
            'model_id' => $this->avery->getKey(),
            'status_id' => $awol->getKey(),
            'text' => 'Marked AWOL after 2 consecutive unexcused absences.',
        ]);
        $escalation = AbsenceEscalation::query()->sole();
        $this->assertSame($awol->getKey(), $escalation->status_id);
        $this->assertSame($active->getKey(), $escalation->previous_status_id);
    }

    public function test_correcting_an_absence_withdraws_the_escalation_and_restores_the_status(): void
    {
        $active = Status::factory()->createQuietly(['name' => 'Active']);
        $awol = Status::factory()->createQuietly(['name' => 'AWOL']);
        $this->avery->update(['status_id' => $active->getKey()]);
        $this->settings(['consecutive_absence_threshold' => 2, 'status_id' => $awol->getKey()]);
        $first = $this->report('2027-01-04 20:00:00', RollState::ABSENT);
        AbsenceFollowUpService::followUp($first);
        AbsenceFollowUpService::followUp($this->report('2027-01-11 20:00:00', RollState::ABSENT));

        AfterActionReportService::amend($this->leader, $first, [], [
            $this->avery->getKey() => RollState::EXCUSED,
            $this->leader->getKey() => RollState::PRESENT,
        ]);

        $this->assertSame(0, AbsenceEscalation::query()->count());
        $this->assertSame($active->getKey(), $this->avery->refresh()->status_id);
        $this->assertDatabaseHas('model_has_statuses', [
            'model_id' => $this->avery->getKey(),
            'status_id' => $active->getKey(),
            'text' => 'Returned to Active after an absence was corrected.',
        ]);
    }

    public function test_a_status_changed_since_the_escalation_is_left_alone_when_it_is_withdrawn(): void
    {
        $awol = Status::factory()->createQuietly();
        $discharged = Status::factory()->createQuietly();
        $this->settings(['consecutive_absence_threshold' => 1, 'status_id' => $awol->getKey()]);
        $report = $this->report('2027-01-04 20:00:00', RollState::ABSENT);
        AbsenceFollowUpService::followUp($report);
        $this->avery->refresh()->update(['status_id' => $discharged->getKey()]);

        AfterActionReportService::amend($this->leader, $report, [], [
            $this->avery->getKey() => RollState::PRESENT,
            $this->leader->getKey() => RollState::PRESENT,
        ]);

        $this->assertSame(0, AbsenceEscalation::query()->count());
        $this->assertSame($discharged->getKey(), $this->avery->refresh()->status_id);
    }

    public function test_an_escalation_stands_when_the_streak_still_reaches_the_threshold(): void
    {
        $this->settings(['consecutive_absence_threshold' => 2]);
        $first = $this->report('2027-01-04 20:00:00', RollState::ABSENT);
        AbsenceFollowUpService::followUp($first);
        AbsenceFollowUpService::followUp($this->report('2027-01-11 20:00:00', RollState::ABSENT));
        AbsenceFollowUpService::followUp($this->report('2027-01-18 20:00:00', RollState::ABSENT));

        AfterActionReportService::amend($this->leader, $first, [], [
            $this->avery->getKey() => RollState::PRESENT,
            $this->leader->getKey() => RollState::PRESENT,
        ]);

        $this->assertSame(1, AbsenceEscalation::query()->count());
    }

    public function test_an_amendment_that_newly_marks_a_member_absent_escalates(): void
    {
        Notification::fake();
        $this->settings(['consecutive_absence_threshold' => 2, 'notify_absent_member' => true]);
        AbsenceFollowUpService::followUp($this->report('2027-01-04 20:00:00', RollState::ABSENT));
        $second = $this->report('2027-01-11 20:00:00', RollState::PRESENT);
        AbsenceFollowUpService::followUp($second);

        AfterActionReportService::amend($this->leader, $second, [], [
            $this->avery->getKey() => RollState::ABSENT,
            $this->leader->getKey() => RollState::PRESENT,
        ]);

        $this->assertTrue(AbsenceEscalation::query()->sole()->report->is($second));
        Notification::assertSentToTimes($this->avery, MemberMarkedAbsent::class, 2);
        Notification::assertSentToTimes($this->leader, ConsecutiveAbsencesReached::class, 1);
    }

    public function test_submitting_a_report_follows_up_its_absences(): void
    {
        Notification::fake();
        $this->settings(['notify_absent_member' => true, 'consecutive_absence_threshold' => 1]);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $report = AfterActionReportService::start($this->leader, $evolution, $this->platoon);
        AfterActionReportService::save($report, [], [
            $this->leader->getKey() => RollState::PRESENT,
            $this->avery->getKey() => RollState::ABSENT,
        ]);

        AfterActionReportService::submit($this->leader, $report);

        Notification::assertSentTo($this->avery, MemberMarkedAbsent::class);
        $this->assertTrue(AbsenceEscalation::query()->sole()->user->is($this->avery));
    }

    public function test_saving_a_draft_follows_nothing_up(): void
    {
        Notification::fake();
        $this->settings(['notify_absent_member' => true, 'consecutive_absence_threshold' => 1]);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $report = AfterActionReportService::start($this->leader, $evolution, $this->platoon);

        AfterActionReportService::save($report, [], [$this->avery->getKey() => RollState::ABSENT]);
        AbsenceFollowUpService::followUp($report);

        Notification::assertNothingSent();
        $this->assertSame(0, AbsenceEscalation::query()->count());
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function settings(array $values): void
    {
        $settings = resolve(AbsenceSettings::class);
        $settings->fill($values);
        $settings->save();
    }

    /**
     * Submit a report for an evolution held on the date.
     *
     * @param  array<int, RollState>  $others  the state of other members, keyed by member
     */
    private function report(string $starts, RollState $state, array $others = []): AfterActionReport
    {
        $start = Date::parse($starts);

        $factory = AfterActionReport::factory()
            ->for(Evolution::factory()
                ->for(Event::factory()->state([
                    'name' => 'Drill '.$start->toDateString(),
                    'all_day' => false,
                    'url' => null,
                    'starts' => $start,
                    'ends' => $start->copy()->addHours(2),
                ]))
                ->forUnits($this->platoon))
            ->forUnit($this->platoon)
            ->submitted($this->leader)
            ->withRoll($this->avery, $state);

        collect($others)->each(function (RollState $state, int $userId) use (&$factory): void {
            $factory = $factory->withRoll(User::query()->findOrFail($userId), $state);
        });

        return $factory->createQuietly(['author_id' => $this->leader->getKey()]);
    }
}
