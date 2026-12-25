<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\AfterActionReport;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\WebhookEvent;
use App\Models\Webhook;
use App\Notifications\Tenant\AfterActionReportSubmitted;
use App\Services\AfterActionReportService;
use App\Services\WebhookService;
use App\Traits\DispatchesAutomationEvents;
use Illuminate\Support\Facades\Notification;

class AfterActionReportObserver
{
    use DispatchesAutomationEvents;

    public function updated(AfterActionReport $report): void
    {
        if (! $report->wasChanged('status') || $report->status !== AfterActionReportStatus::SUBMITTED) {
            return;
        }

        $superiors = AfterActionReportService::superiors($report);

        if ($superiors->isNotEmpty()) {
            Notification::send($superiors, new AfterActionReportSubmitted($report));
        }

        Webhook::query()
            ->whereJsonContains('events', [WebhookEvent::AFTER_ACTION_REPORT_SUBMITTED->value])
            ->each(function (Webhook $webhook) use ($report): void {
                WebhookService::dispatch($webhook, WebhookEvent::AFTER_ACTION_REPORT_SUBMITTED->value, $report);
            });

        $this->dispatchAutomationUpdated($report, AutomationTrigger::AFTER_ACTION_REPORT_SUBMITTED);
    }
}
