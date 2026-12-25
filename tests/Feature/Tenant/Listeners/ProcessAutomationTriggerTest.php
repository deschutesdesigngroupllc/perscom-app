<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Listeners;

use App\Contracts\AutomationTriggerable;
use App\Events\Automations\UserCreated;
use App\Listeners\ProcessAutomationTrigger;
use App\Models\Automation;
use App\Models\AutomationLog;
use App\Models\Enums\AutomationLogStatus;
use App\Models\Enums\AutomationTrigger;
use App\Models\ServiceRecord;
use App\Models\User;
use App\Services\AutomationService;
use Mockery;
use Tests\Feature\Tenant\TenantTestCase;

class ProcessAutomationTriggerTest extends TenantTestCase
{
    public function test_handle_passes_the_event_to_the_automation_service(): void
    {
        $user = User::factory()->createQuietly();
        $event = new UserCreated($user);

        $service = Mockery::spy(AutomationService::class);

        $listener = new ProcessAutomationTrigger($service);
        $listener->handle($event);

        $service->shouldHaveReceived('process')
            ->once()
            ->with($event);
    }

    public function test_handle_accepts_any_automation_triggerable_event(): void
    {
        $event = Mockery::mock(AutomationTriggerable::class);

        $service = Mockery::spy(AutomationService::class);

        $listener = new ProcessAutomationTrigger($service);
        $listener->handle($event);

        $service->shouldHaveReceived('process')
            ->once()
            ->with($event);
    }

    public function test_a_deleted_record_is_processed_after_its_row_is_gone(): void
    {
        Automation::factory()->messageAction()->createQuietly([
            'trigger' => AutomationTrigger::SERVICE_RECORD_DELETED,
            'condition' => 'model["text"] == "Never matches."',
        ]);
        $record = ServiceRecord::factory()->createQuietly(['text' => 'Completed the range.']);

        $record->delete();

        $log = AutomationLog::query()->sole();
        $this->assertSame(AutomationLogStatus::CONDITION_FAILED, $log->status);
        $this->assertSame(ServiceRecord::class, $log->subject_type);
        $this->assertSame($record->getKey(), (int) $log->subject_id);
        $this->assertSame('Completed the range.', data_get($log->context, 'model.text'));
    }

    public function test_a_deleted_member_is_processed_after_their_row_is_gone(): void
    {
        Automation::factory()->messageAction()->createQuietly([
            'trigger' => AutomationTrigger::USER_DELETED,
            'condition' => 'model["name"] == "Never matches."',
        ]);
        $user = User::factory()->createQuietly(['name' => 'Avery Stone']);

        $user->delete();

        $log = AutomationLog::query()->sole();
        $this->assertSame(AutomationLogStatus::CONDITION_FAILED, $log->status);
        $this->assertSame($user->getKey(), (int) $log->subject_id);
        $this->assertSame('Avery Stone', data_get($log->context, 'model.name'));
    }
}
