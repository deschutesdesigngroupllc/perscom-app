<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Observers;

use App\Events\Automations\RecordUpdated;
use App\Models\AfterActionReport;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\RollState;
use App\Models\Enums\WebhookEvent;
use App\Models\Evolution;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\Tenant\AfterActionReportSubmitted;
use App\Services\AfterActionReportService;
use Illuminate\Support\Facades\Event as EventDispatcher;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\WebhookServer\CallWebhookJob;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class AfterActionReportObserverTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected User $leader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();

        $this->leader = $this->member($this->platoon, $this->commander);
    }

    public function test_submitting_tells_the_next_leader_up_and_not_the_author(): void
    {
        Notification::fake();
        $companyLeader = $this->member($this->company, $this->commander);
        $battalionLeader = $this->member($this->battalion, $this->commander);

        AfterActionReportService::submit($this->leader, $this->markedDraft());

        Notification::assertSentTo($companyLeader, AfterActionReportSubmitted::class);
        Notification::assertNotSentTo($battalionLeader, AfterActionReportSubmitted::class);
        Notification::assertNotSentTo($this->leader, AfterActionReportSubmitted::class);
    }

    public function test_submitting_falls_back_to_the_nearest_unit_above_that_has_a_leader(): void
    {
        Notification::fake();
        $battalionLeader = $this->member($this->battalion, $this->commander);

        AfterActionReportService::submit($this->leader, $this->markedDraft());

        Notification::assertSentTo($battalionLeader, AfterActionReportSubmitted::class);
    }

    public function test_submitting_falls_back_to_staff_when_no_unit_above_has_a_leader(): void
    {
        Notification::fake();
        $staff = $this->staff();

        AfterActionReportService::submit($this->leader, $this->markedDraft());

        Notification::assertSentTo($staff, AfterActionReportSubmitted::class);
    }

    public function test_a_report_for_the_whole_evolution_tells_the_leaders_above_each_unit_once(): void
    {
        Notification::fake();
        $battalionLeader = $this->member($this->battalion, $this->commander);
        $otherLeader = $this->member($this->otherCompany, $this->commander);
        $report = AfterActionReport::factory()
            ->for(Evolution::factory()->forUnits($this->company, $this->otherCompany))
            ->withRoll($otherLeader)
            ->createQuietly(['author_id' => $otherLeader->getKey()]);

        AfterActionReportService::submit($otherLeader, $report);

        Notification::assertSentToTimes($battalionLeader, AfterActionReportSubmitted::class, 1);
        Notification::assertNotSentTo($otherLeader, AfterActionReportSubmitted::class);
    }

    public function test_saving_a_draft_tells_nobody(): void
    {
        Notification::fake();
        $this->member($this->company, $this->commander);
        $report = $this->markedDraft();

        AfterActionReportService::save($report, ['summary' => 'Still writing.'], [
            $this->leader->getKey() => RollState::PRESENT,
        ]);

        Notification::assertNothingSent();
    }

    public function test_submitting_fires_the_automation_trigger(): void
    {
        EventDispatcher::fake([RecordUpdated::class]);
        $report = $this->markedDraft();

        AfterActionReportService::submit($this->leader, $report);

        EventDispatcher::assertDispatched(
            RecordUpdated::class,
            fn (RecordUpdated $event): bool => $event->getSubject()->is($report)
                && $event->getTriggerType() === AutomationTrigger::AFTER_ACTION_REPORT_SUBMITTED->value,
        );
    }

    public function test_saving_a_draft_does_not_fire_the_automation_trigger(): void
    {
        EventDispatcher::fake([RecordUpdated::class]);
        $report = $this->markedDraft();

        AfterActionReportService::save($report, ['summary' => 'Still writing.'], []);

        EventDispatcher::assertNotDispatched(RecordUpdated::class);
    }

    public function test_submitting_sends_the_webhook(): void
    {
        Queue::fake();
        Webhook::factory()->state([
            'events' => [WebhookEvent::AFTER_ACTION_REPORT_SUBMITTED],
        ])->create();

        AfterActionReportService::submit($this->leader, $this->markedDraft());

        Queue::assertPushed(CallWebhookJob::class);
    }

    public function test_the_trigger_is_offered_to_automations_with_the_report_as_its_model(): void
    {
        $trigger = AutomationTrigger::AFTER_ACTION_REPORT_SUBMITTED;

        $this->assertSame('After-Action Report Submitted', $trigger->getLabel());
        $this->assertSame(AfterActionReport::class, $trigger->getModelClass());
        $this->assertSame(
            [$trigger->value => 'After-Action Report Submitted'],
            AutomationTrigger::groupedOptions()['After-Action Report'],
        );
        $this->assertSame($trigger->value, WebhookEvent::AFTER_ACTION_REPORT_SUBMITTED->value);
    }

    /**
     * Start a draft for the platoon with every member marked.
     */
    protected function markedDraft(): AfterActionReport
    {
        $report = AfterActionReportService::start(
            $this->leader,
            Evolution::factory()->forUnits($this->platoon)->createQuietly(),
            $this->platoon,
        );

        return AfterActionReportService::save($report, [], [$this->leader->getKey() => RollState::PRESENT]);
    }
}
