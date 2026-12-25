<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\AfterActionReport;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\WebhookEvent;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\Tenant\AfterActionReportReturned;
use App\Notifications\Tenant\AfterActionReportReviewed;
use App\Notifications\Tenant\AfterActionReportSubmitted;
use App\Services\AfterActionReportService;
use App\Services\WebhookService;
use App\Traits\DispatchesAutomationEvents;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

class AfterActionReportObserver
{
    use DispatchesAutomationEvents;

    public function updated(AfterActionReport $report): void
    {
        if (! $report->wasChanged('status')) {
            return;
        }

        match ($report->status) {
            AfterActionReportStatus::SUBMITTED => $this->submitted($report),
            AfterActionReportStatus::REVIEWED => $this->reviewed($report),
            AfterActionReportStatus::RETURNED => $this->returned($report),
            AfterActionReportStatus::DRAFT => null,
        };
    }

    protected function submitted(AfterActionReport $report): void
    {
        $superiors = AfterActionReportService::superiors($report);

        if ($superiors->isNotEmpty()) {
            Notification::send($superiors, new AfterActionReportSubmitted($report));
        }

        $this->dispatchWebhooks($report, WebhookEvent::AFTER_ACTION_REPORT_SUBMITTED);

        $this->dispatchAutomationUpdated($report, AutomationTrigger::AFTER_ACTION_REPORT_SUBMITTED);
    }

    protected function reviewed(AfterActionReport $report): void
    {
        Notification::send($this->writers($report), new AfterActionReportReviewed($report));

        $this->dispatchWebhooks($report, WebhookEvent::AFTER_ACTION_REPORT_REVIEWED);

        $this->dispatchAutomationUpdated($report, AutomationTrigger::AFTER_ACTION_REPORT_REVIEWED);
    }

    protected function returned(AfterActionReport $report): void
    {
        Notification::send($this->writers($report), new AfterActionReportReturned($report));
    }

    /**
     * Get the members who wrote and submitted the report.
     *
     * @return Collection<int, User>
     */
    protected function writers(AfterActionReport $report): Collection
    {
        return User::query()->whereKey([$report->author_id, $report->submitted_by_id])->get();
    }

    protected function dispatchWebhooks(AfterActionReport $report, WebhookEvent $event): void
    {
        Webhook::query()
            ->whereJsonContains('events', [$event->value])
            ->each(function (Webhook $webhook) use ($report, $event): void {
                WebhookService::dispatch($webhook, $event->value, $report);
            });
    }
}
