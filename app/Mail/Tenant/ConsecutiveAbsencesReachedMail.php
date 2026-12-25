<?php

declare(strict_types=1);

namespace App\Mail\Tenant;

use App\Models\AbsenceEscalation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

use function sprintf;

class ConsecutiveAbsencesReachedMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  list<string>  $missed  the evolutions the member missed, newest first
     */
    public function __construct(
        protected AbsenceEscalation $escalation,
        protected array $missed,
        protected string $url,
    ) {
        //
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'Consecutive absences reached: %s, %d',
                $this->escalation->user?->name,
                $this->escalation->consecutive_absences,
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.tenant.consecutive-absences-reached',
            with: [
                'member' => $this->escalation->user?->name,
                'unit' => $this->escalation->user?->unit?->name,
                'count' => $this->escalation->consecutive_absences,
                'status' => $this->escalation->status?->name,
                'missed' => $this->missed,
                'url' => $this->url,
            ]
        );
    }
}
