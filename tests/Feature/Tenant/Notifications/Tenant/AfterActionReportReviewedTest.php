<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Mail\Tenant\AfterActionReportReviewedMail;
use App\Models\AfterActionReport;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Tenant\AfterActionReportReviewed;
use Tests\Feature\Tenant\TenantTestCase;

class AfterActionReportReviewedTest extends TenantTestCase
{
    public function test_members_can_manage_the_notification(): void
    {
        $this->assertInstanceOf(NotificationCanBeManaged::class, new AfterActionReportReviewed($this->report()));
        $this->assertSame('Reviewed After-Action Reports', AfterActionReportReviewed::notificationTitle());
    }

    public function test_it_reaches_the_author_in_the_dashboard_and_by_email_but_not_organization_channels(): void
    {
        $channels = new AfterActionReportReviewed($this->report())->via(User::factory()->createQuietly());

        $this->assertEqualsCanonicalizing(['broadcast', 'database', 'mail'], $channels);
    }

    public function test_messages_name_the_evolution_the_unit_who_reviewed_it_and_the_comment(): void
    {
        $author = User::factory()->createQuietly();
        $notification = new AfterActionReportReviewed($this->report());

        $database = $notification->toDatabase($author);

        $this->assertSame('After-Action Report Reviewed - Range Day', $database['title']);
        $this->assertStringContainsString(
            'Jane Ramirez reviewed the After-Action Report for Alpha Company at Range Day. '
            .'Comment: Good work on the range.',
            $database['body'],
        );

        $mail = $notification->toMail($author);

        $this->assertInstanceOf(AfterActionReportReviewedMail::class, $mail);
        $mail->assertHasSubject('After-Action Report reviewed: Range Day, Alpha Company');
        $mail->assertSeeInHtml('Good work on the range.');
        $mail->assertSeeInHtml('Jane Ramirez');
    }

    public function test_it_builds_a_discord_embed_with_the_comment(): void
    {
        $message = new AfterActionReportReviewed($this->report())->toDiscord(User::factory()->createQuietly());

        $this->assertSame('', $message->body);
        $this->assertSame('After-Action Report Reviewed - Range Day', $message->embed['title']);
        $this->assertSame('Good work on the range.', $message->embed['description']);
        $this->assertArrayHasKey('url', $message->embed);
        $fields = $message->embed['fields'];
        $this->assertContains(['name' => 'Filed For', 'value' => 'Alpha Company', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Reviewed By', 'value' => 'Jane Ramirez', 'inline' => true], $fields);
    }

    private function report(): AfterActionReport
    {
        $unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);

        return AfterActionReport::factory()
            ->for(Evolution::factory()
                ->for(Event::factory()->state(['name' => 'Range Day', 'all_day' => false]))
                ->forUnits($unit))
            ->forUnit($unit)
            ->reviewed(User::factory()->createQuietly(['name' => 'Jane Ramirez']), 'Good work on the range.')
            ->createQuietly();
    }
}
