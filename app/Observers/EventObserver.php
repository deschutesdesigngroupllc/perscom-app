<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\Tenant\RemoveDiscordEventPost;
use App\Models\DiscordEventPost;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\WebhookEvent;
use App\Models\Event;
use App\Models\Webhook;
use App\Services\DiscordEventService;
use App\Services\WebhookService;
use App\Traits\DispatchesAutomationEvents;
use Throwable;

class EventObserver
{
    use DispatchesAutomationEvents;

    /**
     * @throws Throwable
     */
    public function created(Event $event): void
    {
        DiscordEventService::queue($event);

        Webhook::query()->whereJsonContains('events', [WebhookEvent::EVENT_CREATED->value])->each(function (Webhook $webhook) use ($event): void {
            WebhookService::dispatch($webhook, WebhookEvent::EVENT_CREATED->value, $event);
        });

        $this->dispatchAutomationCreated($event, AutomationTrigger::EVENT_CREATED);
    }

    public function updated(Event $event): void
    {
        DiscordEventService::queue($event);

        Webhook::query()->whereJsonContains('events', [WebhookEvent::EVENT_UPDATED->value])->each(function (Webhook $webhook) use ($event): void {
            WebhookService::dispatch($webhook, WebhookEvent::EVENT_UPDATED->value, $event);
        });

        $this->dispatchAutomationUpdated($event, AutomationTrigger::EVENT_UPDATED);
    }

    /**
     * Queue the event's Discord posts for removal.
     */
    public function deleting(Event $event): void
    {
        DiscordEventPost::query()
            ->where('event_id', $event->getKey())
            ->get()
            ->each(fn (DiscordEventPost $post): mixed => dispatch(new RemoveDiscordEventPost(
                $post->channel_id,
                $post->message_id,
                $post->scheduled_event_id,
            )));
    }

    public function deleted(Event $event): void
    {
        Webhook::query()->whereJsonContains('events', [WebhookEvent::EVENT_DELETED->value])->each(function (Webhook $webhook) use ($event): void {
            WebhookService::dispatch($webhook, WebhookEvent::EVENT_DELETED->value, $event);
        });

        $this->dispatchAutomationDeleted($event, AutomationTrigger::EVENT_DELETED);
    }
}
