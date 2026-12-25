<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Models\Enums\NotificationChannel;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class PostOrganizationNotification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Notification $notification, public NotificationChannel $channel)
    {
        $this->afterCommit = true;
    }

    /**
     * Queue one post to a shared channel, held until any future time.
     */
    public static function dispatchAt(
        Notification $notification,
        NotificationChannel $channel,
        ?CarbonInterface $sendAt = null,
    ): PendingDispatch {
        $pending = dispatch(new self($notification, $channel));

        return $sendAt?->isFuture() ? $pending->delay($sendAt) : $pending;
    }

    public function handle(): void
    {
        $sender = User::query()->first();

        if (! $sender instanceof User) {
            return;
        }

        NotificationFacade::sendNow($sender, $this->notification, [$this->channel->getChannel()]);
    }
}
