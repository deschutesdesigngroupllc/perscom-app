<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Models\Enums\NotificationChannel;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Notifications\Tenant\NewTaskAssignment;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class NewTaskAssignmentTest extends TenantTestCase
{
    use ConfiguresDiscord;

    public function test_a_member_with_discord_messages_gets_the_task_there(): void
    {
        $this->connectDiscord();
        $member = User::factory()->createQuietly(['discord_private_channel_id' => 'dm-1']);
        $assignment = TaskAssignment::factory()->createQuietly([
            'user_id' => $member->getKey(),
            'task_id' => Task::factory()->createQuietly(['title' => 'Update the roster'])->getKey(),
        ]);

        $notification = new NewTaskAssignment($assignment);

        $this->assertContains(NotificationChannel::DISCORD_PRIVATE->getChannel(), $notification->via($member));
        $this->assertSame('New Task: Update the roster', data_get($notification->toDiscord()->embed, 'title'));
    }

    public function test_a_member_without_discord_messages_is_told_the_usual_ways(): void
    {
        $this->connectDiscord();
        $member = User::factory()->createQuietly(['discord_private_channel_id' => null]);

        $assignment = TaskAssignment::factory()->createQuietly(['user_id' => $member->getKey()]);

        $this->assertSame(['mail', 'database', 'broadcast'], (new NewTaskAssignment($assignment))->via($member));
    }

    public function test_no_discord_message_is_sent_while_discord_is_off(): void
    {
        $this->connectDiscord(['discord_enabled' => false]);
        $member = User::factory()->createQuietly(['discord_private_channel_id' => 'dm-1']);

        $assignment = TaskAssignment::factory()->createQuietly(['user_id' => $member->getKey()]);

        $this->assertSame(['mail', 'database', 'broadcast'], (new NewTaskAssignment($assignment))->via($member));
    }
}
