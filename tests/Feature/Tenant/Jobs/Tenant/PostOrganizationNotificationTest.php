<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Jobs\Tenant;

use App\Jobs\Tenant\PostOrganizationNotification;
use App\Models\Enums\NotificationChannel;
use App\Models\Message;
use App\Notifications\Tenant\NewMessage;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Tenant\TenantTestCase;

class PostOrganizationNotificationTest extends TenantTestCase
{
    public function test_a_post_about_a_deleted_record_is_dropped(): void
    {
        Notification::fake();

        $message = Message::factory()->createQuietly([
            'channels' => [NotificationChannel::DISCORD_PUBLIC],
        ]);
        $notification = new NewMessage($message);
        $message->deleteQuietly();

        PostOrganizationNotification::dispatchAt($notification, NotificationChannel::DISCORD_PUBLIC);

        Notification::assertNothingSent();
    }
}
