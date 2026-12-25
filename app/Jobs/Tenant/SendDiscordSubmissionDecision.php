<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Models\Submission;
use App\Services\DiscordFormService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;

class SendDiscordSubmissionDecision implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public Submission $submission, public bool $approved)
    {
        $this->afterCommit = true;
    }

    /**
     * @throws ConnectionException
     */
    public function handle(): void
    {
        DiscordFormService::sendDecision($this->submission, $this->approved);
    }
}
