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

class MemberMarkedAbsentMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        protected AfterActionReport $report,
        protected string $date,
        protected string $url,
    ) {
        //
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('Marked Absent: %s, %s', $this->report->evolution?->event?->name, $this->date),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.tenant.member-marked-absent',
            with: [
                'name' => $this->report->evolution?->event?->name,
                'date' => $this->date,
                'unit' => $this->report->unit?->name,
                'url' => $this->url,
            ]
        );
    }
}
