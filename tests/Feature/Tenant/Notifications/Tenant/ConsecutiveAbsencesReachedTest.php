<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Filament\App\Resources\UserResource;
use App\Mail\Tenant\ConsecutiveAbsencesReachedMail;
use App\Models\AbsenceEscalation;
use App\Models\AfterActionReport;
use App\Models\Enums\RollState;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Status;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Channels\SlackPublicChannel;
use App\Notifications\Tenant\ConsecutiveAbsencesReached;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Tenant\TenantTestCase;

class ConsecutiveAbsencesReachedTest extends TenantTestCase
{
    protected User $leader;

    protected User $member;

    protected Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);
        $this->leader = User::factory()->createQuietly();
        $this->member = User::factory()->createQuietly([
            'name' => 'Avery Stone',
            'unit_id' => $this->unit->getKey(),
        ]);
    }

    public function test_members_can_manage_the_notification(): void
    {
        $this->assertInstanceOf(NotificationCanBeManaged::class, new ConsecutiveAbsencesReached($this->escalation()));
        $this->assertSame('Consecutive Absences', ConsecutiveAbsencesReached::notificationTitle());
    }

    public function test_it_reaches_a_leader_in_the_dashboard_and_by_email_but_not_organization_channels(): void
    {
        $channels = new ConsecutiveAbsencesReached($this->escalation())->via($this->leader);

        $this->assertEqualsCanonicalizing(['broadcast', 'database', 'mail'], $channels);
    }

    public function test_messages_name_the_member_the_unit_and_the_count_and_link_to_the_profile(): void
    {
        $notification = new ConsecutiveAbsencesReached($this->escalation());

        $database = $notification->toDatabase($this->leader);

        $this->assertSame('Consecutive Absences Reached - Avery Stone', $database['title']);
        $this->assertStringContainsString(
            'Avery Stone of Alpha Company has 2 consecutive unexcused absences.',
            $database['body'],
        );
        $this->assertSame(
            UserResource::getUrl('view', ['record' => $this->member], panel: 'app'),
            $database['actions'][0]['url'],
        );
    }

    public function test_the_email_lists_the_evolutions_the_member_missed(): void
    {
        $mail = new ConsecutiveAbsencesReached($this->escalation())->toMail($this->leader);

        $this->assertInstanceOf(ConsecutiveAbsencesReachedMail::class, $mail);
        $mail->assertHasSubject('Consecutive absences reached: Avery Stone, 2');
        $mail->assertSeeInOrderInHtml([
            'Avery Stone',
            'Alpha Company',
            'AWOL',
            'Night Navigation on Mon, Jan 11, 2027',
            'Range Day on Mon, Jan 4, 2027',
        ]);
    }

    public function test_it_builds_a_discord_embed_listing_the_missed_evolutions(): void
    {
        $message = new ConsecutiveAbsencesReached($this->escalation())->toDiscord($this->leader);

        $this->assertSame('', $message->body);
        $this->assertSame('Consecutive Absences Reached - Avery Stone', $message->embed['title']);
        $this->assertArrayHasKey('url', $message->embed);
        $fields = $message->embed['fields'];
        $this->assertContains(['name' => 'Member', 'value' => 'Avery Stone', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Unit', 'value' => 'Alpha Company', 'inline' => true], $fields);
        $this->assertContains(['name' => 'Consecutive Absences', 'value' => '2', 'inline' => true], $fields);
        $this->assertContains([
            'name' => 'Missed Evolutions',
            'value' => "Night Navigation on Mon, Jan 11, 2027\nRange Day on Mon, Jan 4, 2027",
            'inline' => false,
        ], $fields);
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

        $sent = new SlackPublicChannel()->send($this->leader, new ConsecutiveAbsencesReached($this->escalation()));

        $this->assertTrue($sent);
        Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C1'
            && Str::contains($request->body(), 'Consecutive Absences Reached - Avery Stone'));
    }

    private function escalation(): AbsenceEscalation
    {
        $this->report('Range Day', '2027-01-04 20:00:00');

        return AbsenceEscalation::factory()->createQuietly([
            'user_id' => $this->member->getKey(),
            'after_action_report_id' => $this->report('Night Navigation', '2027-01-11 20:00:00')->getKey(),
            'status_id' => Status::factory()->createQuietly(['name' => 'AWOL'])->getKey(),
            'consecutive_absences' => 2,
        ]);
    }

    private function report(string $name, string $date): AfterActionReport
    {
        $starts = Date::parse($date);

        return AfterActionReport::factory()
            ->for(Evolution::factory()
                ->for(Event::factory()->state([
                    'name' => $name,
                    'all_day' => false,
                    'starts' => $starts,
                    'ends' => $starts->copy()->addHours(2),
                ]))
                ->forUnits($this->unit))
            ->forUnit($this->unit)
            ->submitted($this->leader)
            ->withRoll($this->member, RollState::ABSENT)
            ->createQuietly();
    }
}
