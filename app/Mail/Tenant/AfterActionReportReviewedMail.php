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

class AfterActionReportReviewedMail extends Mailable implements ShouldQueue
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
                'After-Action Report reviewed: %s, %s',
                $this->report->evolution?->event?->name,
                $this->subjectOfReport,
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.tenant.after-action-report-reviewed',
            with: [
                'name' => $this->report->evolution?->event?->name,
                'unit' => $this->subjectOfReport,
                'reviewedBy' => $this->report->reviewedBy?->name,
                'comment' => $this->report->review_comment,
                'url' => $this->url,
            ]
        );
    }
}
