<?php

declare(strict_types=1);

namespace App\Actions\Messages;

use App\Jobs\Tenant\PostOrganizationNotification;
use App\Models\Enums\NotificationChannel;
use App\Models\Message;
use App\Models\User;
use App\Notifications\Tenant\NewMessage;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Notification;
use Throwable;

class SendMessage
{
    /**
     * @throws Throwable
     */
    public static function handle(Message $message, ?CarbonInterface $sendAt = null): void
    {
        if (! self::canSendNotification($message)) {
            return;
        }

        $recipients = filled($message->recipients)
            ? $message->recipients->map(fn ($id): ?User => User::find($id))
            : User::all();

        Notification::send($recipients, new NewMessage($message, $sendAt));

        NotificationChannel::organizationWide($message->channels)->each(
            fn (NotificationChannel $channel): PendingDispatch => PostOrganizationNotification::dispatchAt(
                new NewMessage($message, $sendAt),
                $channel,
                $sendAt ?? $message->send_at,
            ),
        );
    }

    public static function canSendNotification(Message $message): bool
    {
        $message->loadMissing(['schedule']);

        if (filled($message->schedule) && $message->schedule->has_passed) {
            return false;
        }

        if (filled($message->schedule) && blank($message->schedule->next_occurrence)) {
            return false;
        }

        return filled($message->channels);
    }
}
