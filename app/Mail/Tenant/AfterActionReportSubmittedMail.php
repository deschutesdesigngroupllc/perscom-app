<?php

declare(strict_types=1);

namespace App\Mail\Tenant;

use App\Models\AfterActionReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

use function sprintf;

class AfterActionReportSubmittedMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        protected AfterActionReport $report,
        protected string $subjectOfReport,
        protected string $url,
    ) {
        //
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'After-Action Report submitted: %s, %s',
                $this->report->evolution?->event?->name,
                $this->subjectOfReport,
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.tenant.after-action-report-submitted',
            with: [
                'name' => $this->report->evolution?->event?->name,
                'unit' => $this->subjectOfReport,
                'submittedBy' => $this->report->submittedBy?->name,
                'summary' => $this->report->summary,
                'url' => $this->url,
            ]
        );
    }
}
