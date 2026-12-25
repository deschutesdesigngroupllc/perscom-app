<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Integrations;

use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\FieldType;
use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Field;
use App\Models\Form;
use App\Models\Schedule;
use App\Models\Status;
use App\Models\Submission;
use App\Models\Unit;
use App\Models\User;
use App\Services\SettingsService;
use App\Settings\DashboardSettings;
use App\Settings\IntegrationSettings;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Support\Facades\Date;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Tenant\TenantTestCase;

use function sprintf;

class DiscordInteractionsControllerTest extends TenantTestCase
{
    protected string $secretKey;

    protected function setUp(): void
    {
        parent::setUp();

        $keypair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keypair);

        config(['services.discord.public_key' => bin2hex(sodium_crypto_sign_publickey($keypair))]);

        $this->tenant->forceFill(['discord_guild_id' => 'guild-1'])->save();
    }

    public function test_unsigned_requests_are_rejected(): void
    {
        $this->call('POST', route('integrations.discord.interactions'), content: json_encode(['type' => 1]))
            ->assertUnauthorized();
    }

    public function test_requests_with_a_bad_signature_are_rejected(): void
    {
        $body = (string) json_encode(['type' => 1]);

        $this->call('POST', route('integrations.discord.interactions'), server: [
            'HTTP_X_SIGNATURE_ED25519' => str_repeat('a', 128),
            'HTTP_X_SIGNATURE_TIMESTAMP' => (string) Date::now()->getTimestamp(),
        ], content: $body)->assertUnauthorized();
    }

    public function test_ping_is_answered_with_pong(): void
    {
        $this->interact(['type' => 1])->assertOk()->assertExactJson(['type' => 1]);
    }

    public function test_servers_that_are_not_connected_are_told_so(): void
    {
        $this->interact($this->command('roster', guildId: 'someone-elses-guild'))
            ->assertOk()
            ->assertJsonPath('data.flags', 64)
            ->assertJsonPath('data.content', 'This Discord server is not connected to a PERSCOM organization. An administrator can connect it from Settings → Integrations.');
    }

    public function test_profile_shows_a_public_profile_to_the_server(): void
    {
        $this->setPublicProfiles(true);

        $member = User::factory()->createQuietly(['name' => 'Jabari Willms', 'approved' => true, 'discord_user_id' => 'discord-member']);

        $response = $this->interact($this->command('profile', [['name' => 'member', 'type' => 6, 'value' => 'discord-member']], invoker: 'stranger'))
            ->assertOk()
            ->assertJsonPath('type', 4)
            ->assertJsonPath('data.embeds.0.title', 'Jabari Willms')
            ->assertJsonMissingPath('data.flags');

        $this->assertStringContainsString('/card.png', (string) $response->json('data.embeds.0.image.url'));
        $this->assertStringContainsString((string) $member->refresh()->public_profile_key, (string) $response->json('data.embeds.0.url'));
    }

    public function test_private_profiles_are_not_shown_to_unlinked_discord_users(): void
    {
        $this->setPublicProfiles(false);

        User::factory()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-member']);

        $this->interact($this->command('profile', [['name' => 'member', 'type' => 6, 'value' => 'discord-member']], invoker: 'stranger'))
            ->assertJsonPath('data.content', 'That member’s service profile is private.')
            ->assertJsonPath('data.flags', 64);
    }

    public function test_rsvp_registers_the_linked_member(): void
    {
        $member = $this->linkedMember();
        $event = Event::factory()->createQuietly([
            'name' => 'Exercise Robin Sage',
            'starts' => now()->addDays(3),
            'ends' => now()->addDays(3)->addHours(4),
            'registration_enabled' => true,
            'registration_deadline' => null,
        ]);

        $this->interact($this->command('rsvp', [
            ['name' => 'event', 'type' => 3, 'value' => (string) $event->getKey()],
            ['name' => 'status', 'type' => 3, 'value' => 'tentative'],
        ], invoker: 'discord-admin'))
            ->assertJsonPath('data.content', 'You’re marked **tentative** for **Exercise Robin Sage**.');

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $event->getKey(),
            'user_id' => $member->getKey(),
            'status' => EventRegistrationStatus::TENTATIVE->value,
        ]);
    }

    public function test_private_profiles_are_not_shown_to_linked_members_without_permission(): void
    {
        $this->setPublicProfiles(false);

        User::factory()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-member']);
        User::factory()->withoutRoles()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-recruit']);

        $this->interact($this->command('profile', [['name' => 'member', 'type' => 6, 'value' => 'discord-member']], invoker: 'discord-recruit'))
            ->assertJsonPath('data.content', 'That member’s service profile is private.');
    }

    public function test_private_profiles_are_shown_to_members_who_can_view_them(): void
    {
        $this->setPublicProfiles(false);
        $this->linkedMember();

        User::factory()->createQuietly(['name' => 'Jabari Willms', 'approved' => true, 'discord_user_id' => 'discord-member']);

        $this->interact($this->command('profile', [['name' => 'member', 'type' => 6, 'value' => 'discord-member']], invoker: 'discord-admin'))
            ->assertJsonPath('data.embeds.0.title', 'Jabari Willms')
            ->assertJsonPath('data.flags', 64);
    }

    public function test_members_can_see_their_own_private_profile(): void
    {
        $this->setPublicProfiles(false);

        User::factory()->createQuietly(['name' => 'Jabari Willms', 'approved' => true, 'discord_user_id' => 'discord-recruit']);

        $this->interact($this->command('profile', invoker: 'discord-recruit'))
            ->assertJsonPath('data.embeds.0.title', 'Jabari Willms')
            ->assertJsonPath('data.flags', 64);
    }

    public function test_rsvp_to_a_repeating_event_records_a_response_for_the_selected_date(): void
    {
        $this->travelTo(Date::parse('2026-06-20 12:00:00'));

        $member = $this->linkedMember();
        $event = $this->repeatingEvent();
        $selected = Date::parse('2026-06-25 20:00:00');

        $this->interact($this->command('rsvp', [
            ['name' => 'event', 'type' => 3, 'value' => $event->getKey().'|'.$selected->getTimestamp()],
            ['name' => 'status', 'type' => 3, 'value' => 'not_going'],
        ]))->assertJsonPath('data.content', sprintf('You’re marked **not going** for **Weekly Drill** on <t:%d:F>.', $selected->getTimestamp()));

        $registration = EventRegistration::query()->where('event_id', $event->getKey())->where('user_id', $member->getKey())->sole();

        $this->assertSame(EventRegistrationStatus::NOT_GOING, $registration->status);
        $this->assertSame(Date::parse('2026-06-25 20:00:00')->getTimestamp(), $registration->occurrence?->starts->getTimestamp());
    }

    public function test_rsvp_rejects_statuses_members_cannot_choose(): void
    {
        $member = $this->linkedMember();
        $event = Event::factory()->createQuietly([
            'starts' => now()->addDays(3),
            'ends' => now()->addDays(3)->addHours(4),
            'registration_enabled' => true,
            'registration_deadline' => null,
        ]);

        $this->interact($this->command('rsvp', [
            ['name' => 'event', 'type' => 3, 'value' => (string) $event->getKey()],
            ['name' => 'status', 'type' => 3, 'value' => 'attended'],
        ]))->assertJsonPath('data.content', 'That is not a valid response for this event.');

        $this->assertDatabaseMissing('events_registrations', ['event_id' => $event->getKey(), 'user_id' => $member->getKey()]);
    }

    public function test_rsvp_to_an_ended_event_is_refused(): void
    {
        $member = $this->linkedMember();
        $event = Event::factory()->createQuietly([
            'starts' => now()->subDays(3),
            'ends' => now()->subDays(3)->addHour(),
            'all_day' => false,
            'registration_enabled' => true,
            'registration_deadline' => null,
        ]);

        $this->interact($this->command('rsvp', [
            ['name' => 'event', 'type' => 3, 'value' => $event->getKey().'|'.$event->starts->getTimestamp()],
        ]))->assertJsonPath('data.content', 'This event has already ended.');

        $this->assertDatabaseMissing('events_registrations', ['event_id' => $event->getKey(), 'user_id' => $member->getKey()]);
    }

    public function test_events_lists_upcoming_dates_of_repeating_events(): void
    {
        $this->travelTo(Date::parse('2026-06-20 12:00:00'));

        $this->linkedMember();
        $this->repeatingEvent();

        $this->interact($this->command('events'))
            ->assertJsonPath('data.embeds.0.fields.0.name', 'Weekly Drill')
            ->assertJsonPath('data.embeds.0.fields.0.value', sprintf("<t:%d:F>\nNot RSVP’d", Date::parse('2026-06-25 20:00:00')->getTimestamp()));
    }

    public function test_roster_reports_the_whole_size_of_a_large_unit(): void
    {
        $this->linkedMember();
        $unit = Unit::factory()->createQuietly(['name' => 'Station 4']);
        User::factory()->count(27)->createQuietly(['unit_id' => $unit->getKey()]);

        $response = $this->interact($this->command('roster', [
            ['name' => 'unit', 'type' => 3, 'value' => (string) $unit->getKey()],
        ]));

        $this->assertStringContainsString(
            '27 members · Showing the first 25',
            (string) $response->json('data.embeds.0.footer.text'),
        );
    }

    public function test_the_going_button_records_the_rsvp_and_redraws_the_post(): void
    {
        $member = $this->linkedMember();
        $event = $this->oneTimeEvent();

        $this->interact($this->button(sprintf('rsvp:going:%d|%d', $event->getKey(), $event->starts->getTimestamp())))
            ->assertJsonPath('type', 7)
            ->assertJsonPath('data.embeds.0.title', $event->name)
            ->assertJsonPath('data.components.0.components.0.label', 'Going');

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $event->getKey(),
            'user_id' => $member->getKey(),
            'status' => EventRegistrationStatus::GOING->value,
        ]);
    }

    public function test_the_check_in_button_marks_the_member_as_attended(): void
    {
        $member = $this->linkedMember();
        $event = $this->oneTimeEvent();
        $this->travelTo($event->starts->copy()->subMinutes(10));

        $this->interact($this->button(sprintf('check-in:%d|%d', $event->getKey(), $event->starts->getTimestamp())))
            ->assertJsonPath('type', 7);

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $event->getKey(),
            'user_id' => $member->getKey(),
            'status' => EventRegistrationStatus::ATTENDED->value,
        ]);
    }

    public function test_checking_in_to_a_repeating_date_shows_the_member_at_once(): void
    {
        $member = $this->linkedMember();
        $event = $this->repeatingEvent();
        $starts = Date::parse('2026-06-25 20:00:00');
        $this->travelTo($starts->copy()->subMinutes(10));

        $response = $this->interact(
            $this->button(sprintf('check-in:%d|%d', $event->getKey(), $starts->getTimestamp())),
        )->assertJsonPath('type', 7);

        $this->assertSame(
            $member->display_name,
            collect($response->json('data.embeds.0.fields'))->firstWhere('name', 'Checked In (1)')['value'] ?? null,
        );
    }

    public function test_checking_in_early_is_refused(): void
    {
        $this->linkedMember();
        $event = $this->oneTimeEvent();

        $this->interact($this->button(sprintf('check-in:%d|%d', $event->getKey(), $event->starts->getTimestamp())))
            ->assertJsonPath('type', 4)
            ->assertJsonPath('data.flags', 64);

        $this->assertDatabaseEmpty('events_registrations');
    }

    public function test_event_buttons_need_a_linked_account(): void
    {
        $event = $this->oneTimeEvent();

        $this->interact(
            $this->button(sprintf('rsvp:going:%d|%d', $event->getKey(), $event->starts->getTimestamp()), 'stranger'),
        )
            ->assertJsonPath('type', 4)
            ->assertJsonPath('data.flags', 64);

        $this->assertDatabaseEmpty('events_registrations');
    }

    public function test_event_buttons_respect_permissions(): void
    {
        User::factory()->withoutRoles()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-guest']);
        $event = $this->oneTimeEvent();

        $this->interact(
            $this->button(
                sprintf('rsvp:going:%d|%d', $event->getKey(), $event->starts->getTimestamp()),
                'discord-guest',
            ),
        )
            ->assertJsonPath('data.content', 'You do not have permission to do that in PERSCOM.');

        $this->assertDatabaseEmpty('events_registrations');
    }

    public function test_a_public_form_opens_for_someone_without_an_account(): void
    {
        $form = $this->offeredForm(['is_public' => true]);

        $this->interact($this->button(sprintf('form:open:%d', $form->getKey()), 'stranger'))
            ->assertJsonPath('type', 9)
            ->assertJsonPath('data.custom_id', sprintf('form:%d', $form->getKey()))
            ->assertJsonPath('data.components.0.type', 18)
            ->assertJsonPath('data.components.0.component.required', true);
    }

    public function test_a_private_form_needs_a_linked_account(): void
    {
        $form = $this->offeredForm(['is_public' => false]);

        $this->interact($this->button(sprintf('form:open:%d', $form->getKey()), 'stranger'))->assertJsonPath('type', 4);
        $this->interact($this->modalSubmit($form, 'Hello', 'stranger'))->assertJsonPath('type', 4);

        $this->assertDatabaseEmpty('submissions');
    }

    public function test_a_completed_form_becomes_a_submission(): void
    {
        $form = $this->offeredForm(['is_public' => true, 'success_message' => 'Talk soon.']);

        $this->interact($this->modalSubmit($form, 'I like ladders', 'stranger'))
            ->assertJsonPath('data.content', 'Talk soon.');

        $submission = Submission::query()->sole();
        $this->assertSame('I like ladders', $submission->getAttribute('reason'));
        $this->assertSame('stranger', $submission->discord_sender_id);
        $this->assertNull($submission->user_id);
    }

    public function test_a_question_about_discord_names_keeps_its_answer(): void
    {
        $form = $this->offeredForm(['is_public' => true]);
        $form->fields()->first()->update(['key' => 'discord_username']);

        $this->interact($this->modalSubmit($form, 'ladder.fan', 'stranger'));

        $submission = Submission::query()->sole();
        $this->assertSame('ladder.fan', $submission->getAttribute('discord_username'));
        $this->assertSame('stranger', $submission->discord_sender_name);
    }

    public function test_answers_that_break_the_forms_rules_are_refused(): void
    {
        $form = $this->offeredForm(['is_public' => true]);

        $this->interact($this->modalSubmit($form, '', 'stranger'))
            ->assertJsonPath('data.components.0.components.0.label', 'Try Again');

        $this->assertDatabaseEmpty('submissions');
    }

    public function test_a_member_with_the_default_role_can_open_a_private_form(): void
    {
        $form = $this->offeredForm(['is_public' => false]);
        User::factory()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-recruit']);

        $this->interact($this->button(sprintf('form:open:%d', $form->getKey()), 'discord-recruit'))
            ->assertJsonPath('type', 9);
    }

    public function test_a_member_without_access_is_refused_a_private_form(): void
    {
        $form = $this->offeredForm(['is_public' => false]);
        User::factory()->withoutRoles()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-guest']);
        $refusal = 'You do not have permission to do that in PERSCOM.';

        $this->interact($this->button(sprintf('form:open:%d', $form->getKey()), 'discord-guest'))
            ->assertJsonPath('data.content', $refusal);
        $this->interact($this->modalSubmit($form, 'Hello', 'discord-guest'))
            ->assertJsonPath('data.content', $refusal);

        $this->assertDatabaseEmpty('submissions');
    }

    public function test_the_form_command_says_when_there_are_no_forms(): void
    {
        $this->offeredForm(['is_public' => false]);

        $this->interact($this->command('form', invoker: 'stranger'))->assertJsonPath(
            'data.content',
            'There are no forms open to everyone right now. Members can use /link to see theirs.',
        );
    }

    public function test_the_form_command_introduces_the_only_form(): void
    {
        $this->offeredForm(['is_public' => true, 'name' => 'Application']);

        $this->interact($this->command('form', invoker: 'stranger'))
            ->assertJsonPath('data.embeds.0.title', 'Application')
            ->assertJsonPath('data.components.0.components.*.label', ['Fill Out Here', 'Fill Out on the Web']);
    }

    public function test_the_form_command_offers_a_choice_of_several_forms(): void
    {
        $this->offeredForm(['is_public' => true, 'name' => 'Application']);
        $this->offeredForm(['is_public' => true, 'name' => 'Leave Request']);

        $this->interact($this->command('form', invoker: 'stranger'))
            ->assertJsonPath('data.content', 'Which form would you like to fill out?')
            ->assertJsonPath('data.components.0.components.*.label', ['Application', 'Leave Request']);
    }

    public function test_the_form_command_introduces_the_chosen_form(): void
    {
        $this->offeredForm(['is_public' => true, 'name' => 'Application']);
        $chosen = $this->offeredForm(['is_public' => true, 'name' => 'Leave Request']);

        $this->interact($this->command('form', [
            ['name' => 'name', 'type' => 3, 'value' => (string) $chosen->getKey()],
        ], invoker: 'stranger'))->assertJsonPath('data.embeds.0.title', 'Leave Request');
    }

    public function test_a_form_discord_cannot_show_only_links_to_the_web(): void
    {
        $form = $this->offeredForm(['is_public' => true]);
        $form->fields()->attach(
            Field::factory()->createQuietly(['type' => FieldType::FIELD_FILE, 'hidden' => false]),
        );

        $this->interact($this->command('form', invoker: 'stranger'))
            ->assertJsonPath('data.components.0.components.*.label', ['Fill Out on the Web']);
    }

    public function test_form_autocomplete_suggests_public_forms_to_unlinked_users(): void
    {
        $public = $this->offeredForm(['is_public' => true, 'name' => 'Application']);
        $this->offeredForm(['is_public' => false, 'name' => 'Leave Request']);

        $this->autocomplete('form', 'name', 'stranger')->assertJsonPath(
            'data.choices',
            [['name' => 'Application', 'value' => (string) $public->getKey()]],
        );
    }

    public function test_link_tells_a_linked_member_which_account_it_is(): void
    {
        User::factory()->createQuietly(
            ['name' => 'Jabari Willms', 'approved' => true, 'discord_user_id' => 'discord-recruit'],
        );

        $this->interact($this->command('link', invoker: 'discord-recruit'))
            ->assertJsonPath('data.content', 'Your Discord account is linked to **Jabari Willms**.');
    }

    public function test_link_shows_an_unlinked_user_where_to_connect(): void
    {
        $this->interact($this->command('link', invoker: 'stranger'))
            ->assertJsonPath('data.flags', 64)
            ->assertJsonPath('data.components.0.components.0.label', 'Open Your Profile');
    }

    public function test_only_a_reviewer_can_decide_a_submission(): void
    {
        $form = $this->offeredForm(['is_public' => true]);
        $submission = Submission::factory()->createQuietly(['form_id' => $form->getKey()]);
        User::factory()->withoutRoles()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-guest']);
        $this->linkedMember();
        $approve = sprintf('submission:approve:%d', $submission->getKey());

        $this->interact($this->button($approve, 'discord-guest'))->assertJsonPath('type', 4);
        $this->assertSame(0, $submission->statuses()->count());

        $this->interact($this->button($approve))->assertJsonPath('type', 7);
        $this->assertSame(1, $submission->statuses()->count());
    }

    public function test_commands_require_a_linked_account(): void
    {
        $this->interact($this->command('events', invoker: 'stranger'))
            ->assertJsonPath('data.content', 'Link your Discord account from your PERSCOM profile to do that.');
    }

    public function test_commands_respect_permissions(): void
    {
        User::factory()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-recruit'])->syncRoles([]);

        $this->interact($this->command('events', invoker: 'discord-recruit'))
            ->assertJsonPath('data.content', 'You do not have permission to do that in PERSCOM.');
    }

    public function test_event_autocomplete_lists_matching_upcoming_events(): void
    {
        Event::factory()->createQuietly(['name' => 'Exercise Robin Sage', 'starts' => now()->addDay(), 'ends' => now()->addDay()->addHour()]);
        Event::factory()->createQuietly(['name' => 'Range Day', 'starts' => now()->addDay(), 'ends' => now()->addDay()->addHour()]);
        Event::factory()->createQuietly(['name' => 'Robin Sage Debrief', 'starts' => now()->subDays(3), 'ends' => now()->subDays(3)->addHour()]);
        $this->linkedMember();

        $response = $this->interact([
            'type' => 4,
            'guild_id' => 'guild-1',
            'member' => ['user' => ['id' => 'discord-admin']],
            'data' => ['name' => 'rsvp', 'options' => [['name' => 'event', 'type' => 3, 'value' => 'robin', 'focused' => true]]],
        ])->assertJsonPath('type', 8);

        $this->assertCount(1, $response->json('data.choices'));
        $this->assertStringStartsWith('Exercise Robin Sage', $response->json('data.choices.0.name'));
    }

    public function test_event_autocomplete_lists_upcoming_dates_of_repeating_events(): void
    {
        $this->travelTo(Date::parse('2026-06-20 12:00:00'));

        $event = $this->repeatingEvent();
        $this->linkedMember();

        $response = $this->interact([
            'type' => 4,
            'guild_id' => 'guild-1',
            'member' => ['user' => ['id' => 'discord-admin']],
            'data' => ['name' => 'rsvp', 'options' => [['name' => 'event', 'type' => 3, 'value' => 'drill', 'focused' => true]]],
        ])->assertJsonPath('type', 8);

        $this->assertSame('Weekly Drill · Jun 25', $response->json('data.choices.0.name'));
        $this->assertSame($event->getKey().'|'.Date::parse('2026-06-25 20:00:00')->getTimestamp(), $response->json('data.choices.0.value'));
    }

    public function test_autocomplete_suggests_nothing_to_discord_users_without_a_linked_account(): void
    {
        Unit::factory()->createQuietly(['name' => 'Recon Detachment']);
        Event::factory()->createQuietly(['name' => 'Exercise Robin Sage', 'starts' => now()->addDay(), 'ends' => now()->addDay()->addHour()]);

        $this->autocomplete('roster', 'unit', 'stranger')->assertJsonPath('data.choices', []);
        $this->autocomplete('rsvp', 'event', 'stranger')->assertJsonPath('data.choices', []);
    }

    public function test_autocomplete_suggests_nothing_members_cannot_see(): void
    {
        Unit::factory()->createQuietly(['name' => 'Recon Detachment']);
        Event::factory()->createQuietly(['name' => 'Exercise Robin Sage', 'starts' => now()->addDay(), 'ends' => now()->addDay()->addHour()]);
        User::factory()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-recruit'])->syncRoles([]);

        $this->autocomplete('roster', 'unit', 'discord-recruit')->assertJsonPath('data.choices', []);
        $this->autocomplete('rsvp', 'event', 'discord-recruit')->assertJsonPath('data.choices', []);
    }

    /**
     * Send an autocomplete request for a command option as the given Discord user.
     */
    protected function autocomplete(string $command, string $option, string $invoker): TestResponse
    {
        return $this->interact([
            'type' => 4,
            'guild_id' => 'guild-1',
            'member' => ['user' => ['id' => $invoker]],
            'data' => ['name' => $command, 'options' => [['name' => $option, 'type' => 3, 'value' => '', 'focused' => true]]],
        ])->assertJsonPath('type', 8);
    }

    /**
     * Create a form with one question and offer it in Discord.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function offeredForm(array $attributes): Form
    {
        $form = Form::factory()->createQuietly($attributes);
        $form->fields()->attach(Field::factory()->createQuietly([
            'name' => 'Reason',
            'key' => 'reason',
            'type' => FieldType::FIELD_TEXT,
            'required' => true,
            'hidden' => false,
        ]));

        $settings = resolve(IntegrationSettings::class);
        $settings->discord_settings = [
            ...$settings->discord_settings ?? [],
            'discord_enabled' => true,
            'forms' => [
                ...(array) data_get($settings->discord_settings, 'forms'),
                ['form_id' => $form->getKey(), 'approved_status' => Status::factory()->createQuietly()->getKey()],
            ],
        ];
        $settings->save();

        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    protected function modalSubmit(Form $form, string $answer, string $invoker): array
    {
        return [
            'type' => 5,
            'guild_id' => 'guild-1',
            'member' => ['user' => ['id' => $invoker, 'username' => $invoker]],
            'data' => [
                'custom_id' => sprintf('form:%d', $form->getKey()),
                'components' => [[
                    'type' => 18,
                    'component' => [
                        'type' => 4,
                        'custom_id' => sprintf('field:%d', $form->fields()->first()->getKey()),
                        'value' => $answer,
                    ],
                ]],
            ],
        ];
    }

    protected function oneTimeEvent(): Event
    {
        $starts = now()->addDays(3)->startOfHour();

        return Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => $starts,
            'ends' => $starts->copy()->addHours(2),
            'registration_enabled' => true,
            'registration_deadline' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function button(string $customId, string $invoker = 'discord-admin'): array
    {
        return [
            'type' => 3,
            'guild_id' => 'guild-1',
            'member' => ['user' => ['id' => $invoker]],
            'data' => ['custom_id' => $customId, 'component_type' => 2],
        ];
    }

    protected function repeatingEvent(): Event
    {
        $start = Date::parse('2026-06-04 20:00:00');
        $event = Event::factory()->createQuietly(['name' => 'Weekly Drill', 'repeats' => true, 'all_day' => false, 'starts' => $start, 'ends' => $start->copy()->addHour(), 'registration_enabled' => true, 'registration_deadline' => null]);
        Schedule::factory()->for($event, 'repeatable')->createQuietly(['start' => $start, 'duration' => 1, 'frequency' => ScheduleFrequency::WEEKLY, 'interval' => 1, 'end_type' => ScheduleEndType::NEVER]);

        return $event;
    }

    protected function linkedMember(): User
    {
        $member = User::factory()->createQuietly(['approved' => true, 'discord_user_id' => 'discord-admin']);
        $member->assignRole(Utils::getSuperAdminName());

        return $member;
    }

    protected function setPublicProfiles(bool $enabled): void
    {
        DashboardSettings::fake(['public_profiles_enabled' => $enabled, 'user_hidden_fields' => []]);

        SettingsService::flush(DashboardSettings::class);
    }

    /**
     * @param  array<int, array<string, mixed>>  $options
     * @return array<string, mixed>
     */
    protected function command(string $name, array $options = [], string $invoker = 'discord-admin', string $guildId = 'guild-1'): array
    {
        return [
            'type' => 2,
            'guild_id' => $guildId,
            'member' => ['user' => ['id' => $invoker]],
            'data' => ['name' => $name, 'options' => $options],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function interact(array $payload): TestResponse
    {
        $body = (string) json_encode($payload);
        $timestamp = (string) Date::now()->getTimestamp();

        return $this->call('POST', route('integrations.discord.interactions'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE_ED25519' => bin2hex(sodium_crypto_sign_detached($timestamp.$body, $this->secretKey)),
            'HTTP_X_SIGNATURE_TIMESTAMP' => $timestamp,
        ], content: $body);
    }
}
