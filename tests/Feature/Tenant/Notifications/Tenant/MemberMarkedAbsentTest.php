<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Mail\Tenant\MemberMarkedAbsentMail;
use App\Models\AfterActionReport;
use App\Models\Enums\RollState;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Channels\SlackPublicChannel;
use App\Notifications\Tenant\MemberMarkedAbsent;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Tenant\TenantTestCase;

class MemberMarkedAbsentTest extends TenantTestCase
{
    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = User::factory()->createQuietly();
    }

    public function test_members_can_manage_the_notification(): void
    {
        $this->assertInstanceOf(NotificationCanBeManaged::class, new MemberMarkedAbsent($this->report()));
        $this->assertSame('Absences', MemberMarkedAbsent::notificationTitle());
    }

    public function test_it_reaches_the_member_in_the_dashboard_and_by_email_but_not_organization_channels(): void
    {
        $channels = new MemberMarkedAbsent($this->report())->via($this->member);

        $this->assertEqualsCanonicalizing(['broadcast', 'database', 'mail'], $channels);
    }

    public function test_messages_name_the_evolution_its_date_and_how_to_follow_up(): void
    {
        $notification = new MemberMarkedAbsent($this->report());

        $database = $notification->toDatabase($this->member);

        $this->assertSame('Marked Absent - Range Day', $database['title']);
        $this->assertStringContainsString(
            'You were marked Absent from Range Day on Mon, Jan 4, 2027. '
            .'If this is a mistake or you had leave, contact your leadership.',
            $database['body'],
        );

        $mail = $notification->toMail($this->member);

        $this->assertInstanceOf(MemberMarkedAbsentMail::class, $mail);
        $mail->assertHasSubject('Marked Absent: Range Day, Mon, Jan 4, 2027');
        $mail->assertSeeInHtml('Range Day');
        $mail->assertSeeInHtml('contact your leadership');
    }

    public function test_it_builds_a_discord_embed_naming_the_evolution(): void
    {
        $message = new MemberMarkedAbsent($this->report())->toDiscord($this->member);

        $this->assertSame('', $message->body);
        $this->assertSame('Marked Absent - Range Day', $message->embed['title']);
        $this->assertArrayHasKey('url', $message->embed);
        $fields = $message->embed['fields'];
        $this->assertContains(['name' => 'Evolution', 'value' => 'Range Day', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Unit', 'value' => 'Alpha Company', 'inline' => true], $fields);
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

        $sent = new SlackPublicChannel()->send($this->member, new MemberMarkedAbsent($this->report()));

        $this->assertTrue($sent);
        Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C1'
            && Str::contains($request->body(), 'Marked Absent - Range Day'));
    }

    private function report(): AfterActionReport
    {
        $unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);
        $starts = Date::parse('2027-01-04 20:00:00');

        return AfterActionReport::factory()
            ->for(Evolution::factory()
                ->for(Event::factory()->state([
                    'name' => 'Range Day',
                    'all_day' => false,
                    'starts' => $starts,
                    'ends' => $starts->copy()->addHours(2),
                ]))
                ->forUnits($unit))
            ->forUnit($unit)
            ->submitted(User::factory()->createQuietly())
            ->withRoll($this->member, RollState::ABSENT)
            ->createQuietly();
    }
}
