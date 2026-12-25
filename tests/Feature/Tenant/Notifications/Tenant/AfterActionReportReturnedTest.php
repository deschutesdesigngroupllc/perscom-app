<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Mail\Tenant\AfterActionReportReturnedMail;
use App\Models\AfterActionReport;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Tenant\AfterActionReportReturned;
use Tests\Feature\Tenant\TenantTestCase;

class AfterActionReportReturnedTest extends TenantTestCase
{
    public function test_members_can_manage_the_notification(): void
    {
        $this->assertInstanceOf(NotificationCanBeManaged::class, new AfterActionReportReturned($this->report()));
        $this->assertSame('Returned After-Action Reports', AfterActionReportReturned::notificationTitle());
    }

    public function test_it_reaches_the_author_in_the_dashboard_and_by_email_but_not_organization_channels(): void
    {
        $channels = new AfterActionReportReturned($this->report())->via(User::factory()->createQuietly());

        $this->assertEqualsCanonicalizing(['broadcast', 'database', 'mail'], $channels);
    }

    public function test_messages_name_the_evolution_the_unit_who_returned_it_and_why(): void
    {
        $author = User::factory()->createQuietly();
        $notification = new AfterActionReportReturned($this->report());

        $database = $notification->toDatabase($author);

        $this->assertSame('After-Action Report Returned - Range Day', $database['title']);
        $this->assertStringContainsString(
            'Jane Ramirez returned the After-Action Report for Alpha Company at Range Day for correction. '
            .'Reason: The roll is missing a member.',
            $database['body'],
        );

        $mail = $notification->toMail($author);

        $this->assertInstanceOf(AfterActionReportReturnedMail::class, $mail);
        $mail->assertHasSubject('After-Action Report returned: Range Day, Alpha Company');
        $mail->assertSeeInHtml('The roll is missing a member.');
        $mail->assertSeeInHtml('Jane Ramirez');
    }

    public function test_it_builds_a_discord_embed_with_the_reason(): void
    {
        $message = new AfterActionReportReturned($this->report())->toDiscord(User::factory()->createQuietly());

        $this->assertSame('', $message->body);
        $this->assertSame('After-Action Report Returned - Range Day', $message->embed['title']);
        $this->assertSame('The roll is missing a member.', $message->embed['description']);
        $this->assertArrayHasKey('url', $message->embed);
        $fields = $message->embed['fields'];
        $this->assertContains(['name' => 'Filed For', 'value' => 'Alpha Company', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Returned By', 'value' => 'Jane Ramirez', 'inline' => true], $fields);
    }

    private function report(): AfterActionReport
    {
        $unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);

        return AfterActionReport::factory()
            ->for(Evolution::factory()
                ->for(Event::factory()->state(['name' => 'Range Day', 'all_day' => false]))
                ->forUnits($unit))
            ->forUnit($unit)
            ->returned(User::factory()->createQuietly(['name' => 'Jane Ramirez']), 'The roll is missing a member.')
            ->createQuietly();
    }
}
