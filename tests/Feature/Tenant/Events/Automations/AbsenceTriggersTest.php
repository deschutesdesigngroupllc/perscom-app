<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Events\Automations;

use App\Events\Automations\ScheduledTriggerFired;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\WebhookEvent;
use App\Models\User;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class AbsenceTriggersTest extends TenantTestCase
{
    /**
     * @return Generator<string, array{AutomationTrigger, WebhookEvent, string, string}>
     */
    public static function triggers(): Generator
    {
        yield 'marked absent' => [
            AutomationTrigger::USER_ABSENT,
            WebhookEvent::USER_ABSENT,
            'user.absent',
            'Member Marked Absent',
        ];
        yield 'consecutive absences' => [
            AutomationTrigger::USER_CONSECUTIVE_ABSENCES,
            WebhookEvent::USER_CONSECUTIVE_ABSENCES,
            'user.consecutive_absences',
            'Consecutive Absences Reached',
        ];
    }

    #[DataProvider('triggers')]
    public function test_the_trigger_is_offered_to_automations_with_the_member_as_its_model(
        AutomationTrigger $trigger,
        WebhookEvent $webhookEvent,
        string $key,
        string $label,
    ): void {
        $this->assertSame($key, $trigger->value);
        $this->assertSame($key, $webhookEvent->value);
        $this->assertSame($label, $trigger->getLabel());
        $this->assertSame(User::class, $trigger->getModelClass());
        $this->assertSame($label, AutomationTrigger::groupedOptions()['User'][$key]);
        $this->assertFalse($trigger->isScheduled());
    }

    #[DataProvider('triggers')]
    public function test_the_example_context_shows_the_report_and_the_count(AutomationTrigger $trigger): void
    {
        $model = $trigger->getExampleContext()['model'];

        $this->assertSame(User::class, $trigger->getExampleContext()['model_type']);
        $this->assertSame(3, $model['consecutive_absences']);
        $this->assertArrayHasKey('after_action_report_id', $model);
        $this->assertArrayHasKey('evolution_id', $model);
        $this->assertArrayHasKey('evolution_name', $model);
    }

    #[DataProvider('triggers')]
    public function test_a_condition_can_read_the_report_and_the_count_beside_the_member(
        AutomationTrigger $trigger,
    ): void {
        $member = User::factory()->createQuietly();

        $event = new ScheduledTriggerFired($member, $trigger, [
            'after_action_report_id' => 7,
            'consecutive_absences' => 3,
        ]);

        $context = $event->getExpressionContext()->toExpressionArray();

        $this->assertSame($trigger->value, $event->getTriggerType());
        $this->assertSame($member->getKey(), $context['model']['id']);
        $this->assertSame(7, $context['model']['after_action_report_id']);
        $this->assertSame(3, $context['model']['consecutive_absences']);
    }
}
