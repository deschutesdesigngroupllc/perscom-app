<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Mail\Tenant\AfterActionReportSubmittedMail;
use App\Models\AfterActionReport;
use App\Models\Enums\RollState;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Channels\SlackPublicChannel;
use App\Notifications\Tenant\AfterActionReportSubmitted;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Tenant\TenantTestCase;

class AfterActionReportSubmittedTest extends TenantTestCase
{
    public function test_members_can_manage_the_notification(): void
    {
        $this->assertInstanceOf(NotificationCanBeManaged::class, new AfterActionReportSubmitted($this->report()));
        $this->assertSame('Submitted After-Action Reports', AfterActionReportSubmitted::notificationTitle());
    }

    public function test_it_reaches_a_leader_in_the_dashboard_and_by_email_but_not_organization_channels(): void
    {
        $channels = new AfterActionReportSubmitted($this->report())->via(User::factory()->createQuietly());

        $this->assertEqualsCanonicalizing(['broadcast', 'database', 'mail'], $channels);
    }

    public function test_messages_name_the_evolution_the_unit_and_who_submitted_it(): void
    {
        $leader = User::factory()->createQuietly();
        $notification = new AfterActionReportSubmitted($this->report());

        $database = $notification->toDatabase($leader);

        $this->assertSame('After-Action Report Submitted - Range Day', $database['title']);
        $this->assertStringContainsString(
            'Jane Ramirez submitted the After-Action Report for Alpha Company at Range Day.',
            $database['body'],
        );

        $mail = $notification->toMail($leader);

        $this->assertInstanceOf(AfterActionReportSubmittedMail::class, $mail);
        $mail->assertHasSubject('After-Action Report submitted: Range Day, Alpha Company');
        $mail->assertSeeInHtml('Two relays fired before the weather closed the range.');
        $mail->assertSeeInHtml('Jane Ramirez');
    }

    public function test_it_builds_a_discord_embed_counting_the_roll(): void
    {
        $message = new AfterActionReportSubmitted($this->report())->toDiscord(User::factory()->createQuietly());

        $this->assertSame('', $message->body);
        $this->assertSame('After-Action Report Submitted - Range Day', $message->embed['title']);
        $this->assertArrayHasKey('url', $message->embed);
        $fields = $message->embed['fields'];
        $this->assertContains(['name' => 'Filed For', 'value' => 'Alpha Company', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Present', 'value' => '1', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Absent', 'value' => '1', 'inline' => true], $fields);
    }

    public function test_it_posts_to_the_connected_slack_channel(): void
    {
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

        $settings = resolve(IntegrationSettings::class);
        $settings->slack_settings = [
            'slack_enabled' => true,
            'bot_token' => Crypt::encryptString('xoxb-test'),
            'slack_channel' => 'C1',
        ];
        $settings->save();

        $sent = new SlackPublicChannel()->send(
            User::factory()->createQuietly(),
            new AfterActionReportSubmitted($this->report()),
        );

        $this->assertTrue($sent);
        Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C1'
            && Str::contains($request->body(), 'After-Action Report Submitted - Range Day'));
    }

    private function report(): AfterActionReport
    {
        $unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);

        return AfterActionReport::factory()
            ->for(Evolution::factory()
                ->for(Event::factory()->state(['name' => 'Range Day', 'all_day' => false]))
                ->forUnits($unit))
            ->forUnit($unit)
            ->submitted(User::factory()->createQuietly(['name' => 'Jane Ramirez']))
            ->withRoll(User::factory()->createQuietly(), RollState::PRESENT)
            ->withRoll(User::factory()->createQuietly(), RollState::ABSENT)
            ->createQuietly(['summary' => 'Two relays fired before the weather closed the range.']);
    }
}
