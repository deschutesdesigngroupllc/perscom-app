<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\WebhookEvent;
use App\Models\EventRegistration;
use App\Models\Webhook;
use App\Services\DerivedRecordService;
use App\Services\DiscordEventService;
use App\Services\EventAttendanceService;
use App\Services\WebhookService;
use App\Traits\DispatchesAutomationEvents;

class EventRegistrationObserver
{
    use DispatchesAutomationEvents;

    public function created(EventRegistration $registration): void
    {
        DiscordEventService::queue($registration->event);

        $this->dispatchWebhook(WebhookEvent::EVENT_REGISTRATION_CREATED, $registration);

        $this->handleAttendance($registration, created: true);

        DerivedRecordService::syncForAttendance($registration);
    }

    public function updated(EventRegistration $registration): void
    {
        if ($registration->wasChanged('status') || $registration->wasChanged('checked_in_at')) {
            $this->dispatchWebhook(WebhookEvent::EVENT_REGISTRATION_UPDATED, $registration);
        }

        if (! $registration->wasChanged('status')) {
            return;
        }

        DiscordEventService::queue($registration->event);

        $this->handleAttendance($registration, created: false);

        DerivedRecordService::syncForAttendance($registration);
    }

    public function deleted(EventRegistration $registration): void
    {
        DiscordEventService::queue($registration->event);

        $this->dispatchWebhook(WebhookEvent::EVENT_REGISTRATION_DELETED, $registration);
    }

    protected function handleAttendance(EventRegistration $registration, bool $created): void
    {
        [$trigger, $webhookEvent] = match ($registration->status) {
            EventRegistrationStatus::ATTENDED => [AutomationTrigger::EVENT_REGISTRATION_ATTENDED, WebhookEvent::EVENT_REGISTRATION_ATTENDED],
            EventRegistrationStatus::NO_SHOW => [AutomationTrigger::EVENT_REGISTRATION_NO_SHOW, WebhookEvent::EVENT_REGISTRATION_NO_SHOW],
            default => [null, null],
        };

        if (! $trigger instanceof AutomationTrigger || ! $webhookEvent instanceof WebhookEvent) {
            return;
        }

        $this->dispatchWebhook($webhookEvent, $registration);

        if ($created) {
            $this->dispatchAutomationCreated($registration, $trigger);
        } else {
            $this->dispatchAutomationUpdated($registration, $trigger);
        }

        EventAttendanceService::createTrainingRecord($registration);
    }

    /**
     * Fan the registration out to every webhook subscribed to the event.
     */
    protected function dispatchWebhook(WebhookEvent $event, EventRegistration $registration): void
    {
        Webhook::query()
            ->whereJsonContains('events', [$event->value])
            ->each(function (Webhook $webhook) use ($registration, $event): void {
                WebhookService::dispatch($webhook, $event->value, $registration);
            });
    }
}
