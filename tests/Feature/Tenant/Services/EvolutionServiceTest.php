<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Data\Evolutions\ScheduleEvolutionData;
use App\Exceptions\EvolutionAuthorityException;
use App\Models\AssignmentRecord;
use App\Models\Calendar;
use App\Models\Enums\AssignmentRecordType;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\RosterMode;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\TrainingRecord;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Channels\SlackPublicChannel;
use App\Notifications\Tenant\EvolutionScheduled;
use App\Services\EventAttendanceService;
use App\Services\EvolutionService;
use App\Services\SettingsService;
use App\Settings\DashboardSettings;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class EvolutionServiceTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected Calendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();

        $this->calendar = Calendar::factory()->createQuietly();
    }

    public function test_scheduling_from_a_catalog_entry_pre_fills_the_evolution(): void
    {
        $entry = EvolutionCatalog::factory()->producing(EvolutionRecordType::TRAINING)->createQuietly([
            'name' => 'Land Navigation',
            'objective' => 'Navigate between four points at night.',
            'default_duration_minutes' => 90,
        ]);
        $starts = now()->addDay()->startOfHour();

        $evolution = EvolutionService::schedule($this->staff(), [
            'evolution_catalog_id' => $entry->getKey(),
            'calendar_id' => $this->calendar->getKey(),
            'starts' => $starts,
        ]);

        $this->assertSame('Land Navigation', $evolution->event->name);
        $this->assertTrue($starts->copy()->addMinutes(90)->equalTo($evolution->event->ends));
        $this->assertSame('Navigate between four points at night.', $evolution->objective);
        $this->assertSame(EvolutionRecordType::TRAINING, $evolution->record_type);
        $this->assertSame($entry->record_text, $evolution->record_text);
        $this->assertTrue($evolution->catalogEntry->is($entry));
    }

    public function test_values_given_when_scheduling_replace_the_catalog_defaults(): void
    {
        $entry = EvolutionCatalog::factory()->producing(EvolutionRecordType::TRAINING)->createQuietly([
            'default_duration_minutes' => 90,
        ]);
        $starts = now()->addDay()->startOfHour();

        $evolution = EvolutionService::schedule($this->staff(), [
            'evolution_catalog_id' => $entry->getKey(),
            'name' => 'Night Navigation',
            'calendar_id' => $this->calendar->getKey(),
            'starts' => $starts,
            'ends' => $starts->copy()->addHours(3),
            'objective' => 'Navigate without illumination.',
            'record_type' => EvolutionRecordType::COMBAT,
        ]);

        $this->assertSame('Night Navigation', $evolution->event->name);
        $this->assertTrue($starts->copy()->addHours(3)->equalTo($evolution->event->ends));
        $this->assertSame('Navigate without illumination.', $evolution->objective);
        $this->assertSame(EvolutionRecordType::COMBAT, $evolution->record_type);
    }

    public function test_an_ad_hoc_evolution_needs_no_catalog_entry(): void
    {
        $starts = now()->addDay()->startOfHour();

        $evolution = EvolutionService::schedule($this->staff(), new ScheduleEvolutionData(
            calendarId: $this->calendar->getKey(),
            starts: $starts,
            name: 'Range Day',
            ends: $starts->copy()->addHours(2),
            location: 'Range 4',
            reportMode: EvolutionReportMode::WHOLE_EVOLUTION,
        ));

        $this->assertNull($evolution->evolution_catalog_id);
        $this->assertSame(EvolutionRecordType::NONE, $evolution->record_type);
        $this->assertSame(EvolutionReportMode::WHOLE_EVOLUTION, $evolution->report_mode);
        $this->assertDatabaseHas('events', [
            'id' => $evolution->event_id,
            'name' => 'Range Day',
            'calendar_id' => $this->calendar->getKey(),
            'location' => 'Range 4',
            'repeats' => false,
            'registration_enabled' => true,
        ]);
    }

    public function test_an_evolution_takes_one_report_per_unit_unless_told_otherwise(): void
    {
        $evolution = $this->schedule($this->staff());

        $this->assertSame(EvolutionReportMode::PER_UNIT, $evolution->refresh()->report_mode);
    }

    public function test_an_evolution_can_need_no_report(): void
    {
        $evolution = $this->schedule($this->staff(), [$this->company], [
            'report_mode' => EvolutionReportMode::NONE,
        ]);

        $this->assertSame(EvolutionReportMode::NONE, $evolution->refresh()->report_mode);
        $this->assertFalse($evolution->requiresReport());
        $this->assertTrue(EvolutionService::isDecorated($evolution->event));
        $this->assertFalse(EvolutionService::takesTheRoll($evolution->event));
        $this->assertSame([$this->company->getKey()], $evolution->units->modelKeys());
    }

    public function test_attendance_at_an_evolution_that_needs_no_report_creates_no_training_record(): void
    {
        $member = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->schedule($this->staff(), [$this->platoon], ['report_mode' => EvolutionReportMode::NONE]);
        $evolution->event->update(['creates_training_record' => true]);

        EventAttendanceService::recordAttendance($evolution->event, [$member->getKey()]);

        $this->assertSame(0, TrainingRecord::query()->where('user_id', $member->getKey())->count());
    }

    public function test_the_member_who_schedules_an_evolution_is_its_author_and_the_host_of_its_event(): void
    {
        $staff = $this->staff();

        $evolution = $this->schedule($staff);

        $this->assertTrue($evolution->author->is($staff));
        $this->assertTrue($evolution->event->author->is($staff));
    }

    public function test_an_event_knows_the_evolution_that_decorates_it(): void
    {
        $evolution = $this->schedule($this->staff());
        $plain = Event::factory()->createQuietly();

        $this->assertTrue($evolution->event->evolution->is($evolution));
        $this->assertTrue(EvolutionService::isDecorated($evolution->event));
        $this->assertFalse(EvolutionService::isDecorated($plain));
    }

    public function test_deleting_the_event_removes_its_evolution(): void
    {
        $evolution = $this->schedule($this->staff(), [$this->company]);

        $evolution->event->deleteQuietly();

        $this->assertDatabaseMissing('evolutions', ['id' => $evolution->getKey()]);
        $this->assertDatabaseMissing('evolutions_units', ['evolution_id' => $evolution->getKey()]);
    }

    public function test_participating_units_are_the_named_units_and_their_sub_units(): void
    {
        $evolution = $this->schedule($this->staff(), [$this->company]);

        $this->assertSame([$this->company->getKey()], $evolution->units->modelKeys());
        $this->assertEqualsCanonicalizing(
            [$this->company->getKey(), $this->platoon->getKey()],
            EvolutionService::participatingUnitIds($evolution),
        );
    }

    public function test_expected_members_are_the_members_of_the_participating_units(): void
    {
        $inCompany = $this->member($this->company, $this->rifleman);
        $inPlatoon = $this->member($this->platoon, $this->rifleman);
        $this->member($this->otherCompany, $this->rifleman);
        $this->member($this->battalion, $this->rifleman);

        $evolution = $this->schedule($this->staff(), [$this->company]);

        $this->assertEqualsCanonicalizing(
            [$inCompany->getKey(), $inPlatoon->getKey()],
            EvolutionService::expectedMembers($evolution)->modelKeys(),
        );
    }

    public function test_a_member_assigned_through_a_roster_slot_is_expected(): void
    {
        DashboardSettings::fake(['roster_mode' => RosterMode::MANUAL]);
        SettingsService::flush(DashboardSettings::class);

        $unitSlot = $this->unitSlot($this->platoon, $this->rifleman);

        $slotted = User::factory()->unassigned()->createQuietly();
        AssignmentRecord::factory()->create([
            'user_id' => $slotted->getKey(),
            'unit_slot_id' => $unitSlot->getKey(),
            'type' => AssignmentRecordType::PRIMARY,
        ]);

        $evolution = $this->schedule($this->staff(), [$this->company]);

        $this->assertSame([$slotted->getKey()], EvolutionService::expectedMembers($evolution)->modelKeys());
    }

    public function test_expected_members_can_be_limited_to_one_participating_unit(): void
    {
        $this->member($this->company, $this->rifleman);
        $inPlatoon = $this->member($this->platoon, $this->rifleman);
        $this->member($this->otherCompany, $this->rifleman);

        $evolution = $this->schedule($this->staff(), [$this->company]);

        $this->assertSame(
            [$inPlatoon->getKey()],
            EvolutionService::expectedMembers($evolution, $this->platoon)->modelKeys(),
        );
        $this->assertSame([], EvolutionService::expectedMembers($evolution, $this->otherCompany)->modelKeys());
    }

    public function test_a_leader_can_schedule_for_their_unit_and_its_sub_units(): void
    {
        $leader = $this->member($this->company, $this->commander);

        $evolution = $this->schedule($leader, [$this->company, $this->platoon]);

        $this->assertEqualsCanonicalizing(
            [$this->company->getKey(), $this->platoon->getKey()],
            $evolution->units->modelKeys(),
        );
    }

    public function test_a_leader_is_refused_a_unit_they_do_not_lead_or_sit_above(): void
    {
        $leader = $this->member($this->company, $this->commander);

        try {
            $this->schedule($leader, [$this->company, $this->otherCompany]);

            $this->fail('The leader scheduled an evolution for a unit outside their command.');
        } catch (EvolutionAuthorityException $exception) {
            $this->assertStringContainsString($this->otherCompany->name, $exception->getMessage());
        }

        $this->assertDatabaseCount('evolutions', 0);
        $this->assertDatabaseMissing('events', ['name' => 'Range Day']);
    }

    public function test_a_member_who_leads_no_unit_is_refused(): void
    {
        $member = $this->member($this->platoon, $this->rifleman);

        $this->expectException(EvolutionAuthorityException::class);

        $this->schedule($member, [$this->platoon]);
    }

    public function test_staff_may_schedule_for_any_unit(): void
    {
        $evolution = $this->schedule($this->staff(), [$this->battalion, $this->otherCompany]);

        $this->assertEqualsCanonicalizing(
            [$this->battalion->getKey(), $this->otherCompany->getKey()],
            $evolution->units->modelKeys(),
        );
    }

    public function test_the_participating_units_can_be_changed_by_a_member_who_may_act_for_them(): void
    {
        $leader = $this->member($this->company, $this->commander);
        $evolution = $this->schedule($leader, [$this->company]);

        EvolutionService::syncUnits($leader, $evolution, [$this->platoon->getKey()]);

        $this->assertSame([$this->platoon->getKey()], $evolution->refresh()->units->modelKeys());
    }

    public function test_the_participating_units_cannot_be_changed_to_a_unit_outside_the_members_command(): void
    {
        $leader = $this->member($this->company, $this->commander);
        $evolution = $this->schedule($leader, [$this->company]);

        try {
            EvolutionService::syncUnits($leader, $evolution, [$this->otherCompany->getKey()]);

            $this->fail('The leader named a unit outside their command.');
        } catch (EvolutionAuthorityException) {
            $this->assertSame([$this->company->getKey()], $evolution->refresh()->units->modelKeys());
        }
    }

    public function test_expected_members_are_told_when_an_evolution_is_scheduled(): void
    {
        Notification::fake();

        $expected = $this->member($this->platoon, $this->rifleman);
        $unrelated = $this->member($this->otherCompany, $this->rifleman);

        $evolution = $this->schedule($this->staff(), [$this->company]);

        Notification::assertSentTo(
            $expected,
            EvolutionScheduled::class,
            fn (EvolutionScheduled $notification): bool => $notification->evolution->is($evolution),
        );
        Notification::assertNotSentTo($unrelated, EvolutionScheduled::class);
    }

    public function test_an_evolution_can_be_announced_in_a_connected_organization_channel(): void
    {
        Notification::fake();

        $settings = resolve(IntegrationSettings::class);
        $settings->slack_settings = ['slack_enabled' => true, 'bot_token' => 'xoxb-test', 'slack_channel' => 'C1'];
        $settings->save();

        $this->member($this->platoon, $this->rifleman);
        $staff = $this->staff();

        $this->schedule($staff, [$this->company], [
            'announcement_channels' => [NotificationChannel::SLACK, NotificationChannel::DISCORD_PUBLIC],
        ]);

        Notification::assertSentTimes(EvolutionScheduled::class, 2);
        Notification::assertSentTo(
            $staff,
            EvolutionScheduled::class,
            fn (EvolutionScheduled $notification, array $channels): bool => $channels === [SlackPublicChannel::class],
        );
    }

    public function test_attendance_at_a_decorated_event_no_longer_creates_a_training_record(): void
    {
        $member = $this->member($this->platoon, $this->rifleman);
        $evolution = $this->schedule($this->staff(), [$this->platoon]);
        $evolution->event->update(['creates_training_record' => true]);

        EventAttendanceService::recordAttendance($evolution->event, [$member->getKey()]);

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $evolution->event_id,
            'user_id' => $member->getKey(),
            'status' => 'attended',
        ]);
        $this->assertSame(0, TrainingRecord::query()->where('user_id', $member->getKey())->count());
    }

    public function test_attendance_at_a_plain_event_still_creates_a_training_record(): void
    {
        $member = $this->member($this->platoon, $this->rifleman);
        $starts = now()->addHour()->startOfHour();
        $event = Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => $starts,
            'ends' => $starts->copy()->addHour(),
            'creates_training_record' => true,
        ]);

        EventAttendanceService::recordAttendance($event, [$member->getKey()]);

        $this->assertSame(1, TrainingRecord::query()
            ->where('user_id', $member->getKey())
            ->where('event_id', $event->getKey())
            ->count());
    }

    /**
     * @param  array<int, Unit>  $units
     * @param  array<string, mixed>  $attributes
     */
    protected function schedule(User $actor, array $units = [], array $attributes = []): Evolution
    {
        $starts = now()->addDay()->startOfHour();

        return EvolutionService::schedule($actor, [
            'name' => 'Range Day',
            'calendar_id' => $this->calendar->getKey(),
            'starts' => $starts,
            'ends' => $starts->copy()->addHours(2),
            'units' => collect($units)->map(fn (Unit $unit): int => (int) $unit->getKey())->all(),
            ...$attributes,
        ]);
    }
}
