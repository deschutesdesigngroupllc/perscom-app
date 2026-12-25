<?php

declare(strict_types=1);

namespace App\Mail\Tenant;

use App\Models\Evolution;
use App\Models\Unit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

use function sprintf;

class EvolutionScheduledMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(protected Evolution $evolution, protected string $date, protected string $url)
    {
        //
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('Evolution scheduled: %s on %s', $this->evolution->event?->name, $this->date),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.tenant.evolution-scheduled',
            with: [
                'name' => $this->evolution->event?->name,
                'date' => $this->date,
                'location' => $this->evolution->event?->location,
                'objective' => $this->evolution->objective,
                'units' => $this->evolution->units->map(fn (Unit $unit): string => $unit->name)->implode(', '),
                'url' => $this->url,
            ]
        );
    }
}
