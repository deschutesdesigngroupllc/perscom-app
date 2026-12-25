<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Jobs\Tenant\PostDiscordSubmission;
use App\Jobs\Tenant\SendDiscordSubmissionDecision;
use App\Models\Enums\FieldType;
use App\Models\Field;
use App\Models\Form;
use App\Models\Status;
use App\Models\Submission;
use App\Models\User;
use App\Services\DiscordFormService;
use App\Settings\RegistrationSettings;
use Generator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

use function in_array;
use function sprintf;

class DiscordFormServiceTest extends TenantTestCase
{
    use ConfiguresDiscord;

    public static function forms(): Generator
    {
        yield 'five short questions' => [5, FieldType::FIELD_TEXT, 'Question', true];
        yield 'six questions' => [6, FieldType::FIELD_TEXT, 'Question', false];
        yield 'a file upload' => [1, FieldType::FIELD_FILE, 'Question', false];
        yield 'a long question' => [
            1,
            FieldType::FIELD_TEXT,
            'Why would you like to become a member of this organization',
            false,
        ];
        yield 'a select without options' => [1, FieldType::FIELD_SELECT, 'Question', false];
    }

    public static function decisions(): Generator
    {
        yield 'approved with an invitation' => [true, true, true];
        yield 'approved without an invitation' => [true, false, false];
        yield 'declined' => [false, true, false];
    }

    #[DataProvider('forms')]
    public function test_only_forms_discord_can_show_open_there(
        int $count,
        FieldType $type,
        string $name,
        bool $fits,
    ): void {
        $form = Form::factory()->createQuietly();
        Field::factory()->count($count)->createQuietly(['type' => $type, 'name' => $name, 'hidden' => false])
            ->each(function (Field $field) use ($form): void {
                $form->fields()->attach($field);
            });

        $this->assertSame($fits, DiscordFormService::fitsInDiscord($form->fresh()));
    }

    public function test_private_forms_are_offered_only_to_members_who_can_submit_them(): void
    {
        $public = Form::factory()->createQuietly(['is_public' => true]);
        $private = Form::factory()->createQuietly(['is_public' => false]);
        Form::factory()->createQuietly(['is_public' => true]);
        $this->offer($public, $private);

        $member = User::factory()->createQuietly()->syncRoles([])->givePermissionTo('view_submit');
        $this->actingAs($member);

        $this->assertSame([$public->getKey()], DiscordFormService::available(null)->map->getKey()->all());
        $this->assertEqualsCanonicalizing(
            [$public->getKey(), $private->getKey()],
            DiscordFormService::available($member)->map->getKey()->all(),
        );
    }

    public function test_a_submission_from_any_source_is_queued_for_its_forms_review_channel(): void
    {
        Queue::fake();
        $form = Form::factory()->createQuietly();
        $this->offer($form);

        Submission::factory()->create(['form_id' => $form->getKey()]);
        Submission::factory()->create();

        Queue::assertPushedTimes(PostDiscordSubmission::class, 1);
    }

    public function test_the_review_post_shows_the_answers_and_decision_buttons(): void
    {
        Http::fake(['discord.com/api/channels/*' => Http::response(['id' => 'message-1'])]);
        $form = Form::factory()->createQuietly();
        $form->fields()->attach(
            Field::factory()->createQuietly(['name' => 'Reason', 'key' => 'reason', 'type' => FieldType::FIELD_TEXT]),
        );
        $this->offer($form);

        DiscordFormService::postForReview(
            Submission::factory()->createQuietly(['form_id' => $form->getKey(), 'reason' => 'Family trip']),
        );

        Http::assertSent(fn (Request $request): bool => Str::endsWith($request->url(), 'channels/review-1/messages')
            && in_array('Family trip', data_get($request->data(), 'embeds.0.fields.*.value'), true)
            && data_get($request->data(), 'components.0.components.*.label')
=== ['Approve', 'Decline', 'Open in PERSCOM']);
    }

    public function test_long_answers_are_shortened_to_what_discord_accepts(): void
    {
        $form = Form::factory()->createQuietly(['name' => 'Application']);
        $answers = collect(range(1, 8))->mapWithKeys(
            fn (int $number): array => ['answer_'.$number => Str::repeat('a', 1000)],
        );
        $answers->keys()->each(function (string $key) use ($form): void {
            $form->fields()->attach(
                Field::factory()->createQuietly(['name' => $key, 'key' => $key, 'type' => FieldType::FIELD_TEXTAREA]),
            );
        });
        $this->offer($form);
        $submission = Submission::factory()->createQuietly(['form_id' => $form->getKey(), ...$answers->all()]);
        DiscordFormService::decide($submission, true, User::factory()->createQuietly());

        $embed = data_get(DiscordFormService::reviewMessage($submission), 'embeds.0');
        $fields = collect($embed['fields']);

        $this->assertLessThanOrEqual(6000, Str::length($embed['title']) + $fields->sum(
            fn (array $field): int => Str::length($field['name']) + Str::length($field['value']),
        ));
        $this->assertSame(Str::repeat('a', 1000), $fields->firstWhere('name', 'answer_1')['value']);
        $this->assertTrue($fields->contains('name', 'Decision'));
    }

    public function test_a_review_post_discord_refuses_fails(): void
    {
        Http::fake(['discord.com/api/channels/*' => Http::response(status: 400)]);
        $form = Form::factory()->createQuietly();
        $this->offer($form);

        $this->expectException(RuntimeException::class);

        DiscordFormService::postForReview(Submission::factory()->createQuietly(['form_id' => $form->getKey()]));
    }

    public function test_the_review_post_opens_the_submission_without_a_tenant(): void
    {
        $submission = Submission::factory()->createQuietly(['user_id' => null]);
        tenancy()->tenant = null;

        try {
            $message = DiscordFormService::reviewMessage($submission);
        } finally {
            tenancy()->tenant = $this->tenant;
        }

        $this->assertSame(
            sprintf('/submissions/%d', $submission->getKey()),
            parse_url((string) data_get($message, 'components.0.components.0.url'), PHP_URL_PATH),
        );
    }

    public function test_only_the_first_decision_counts(): void
    {
        Queue::fake();
        $form = Form::factory()->createQuietly();
        $this->offer($form);
        $submission = Submission::factory()->createQuietly(['form_id' => $form->getKey()]);
        $reviewer = User::factory()->createQuietly();

        $this->assertTrue(DiscordFormService::decide($submission, true, $reviewer));
        $this->assertFalse(DiscordFormService::decide($submission, false, $reviewer));

        $this->assertSame(1, $submission->statuses()->count());
        Queue::assertPushedTimes(SendDiscordSubmissionDecision::class, 1);
    }

    #[DataProvider('decisions')]
    public function test_the_person_is_told_the_decision(bool $approved, bool $invite, bool $linked): void
    {
        Http::fake(['discord.com/api/*' => Http::response(['id' => 'dm-1'])]);
        RegistrationSettings::fake(['enabled' => true]);
        $form = Form::factory()->createQuietly(['is_public' => true]);
        $this->offer($form);
        $this->connectDiscord(['forms' => [['form_id' => $form->getKey(), 'invite' => $invite]]]);

        $submission = Submission::factory()->createQuietly([
            'form_id' => $form->getKey(),
            'user_id' => null,
            'discord_sender_id' => 'stranger',
        ]);

        DiscordFormService::sendDecision($submission, $approved);

        Http::assertSent(fn (Request $request): bool => Str::endsWith($request->url(), 'channels/dm-1/messages')
            && Str::contains((string) $request['content'], $approved ? 'was approved' : 'was declined')
            && filled($request['components']) === $linked);
    }

    public function test_someone_who_already_joined_is_not_invited_again(): void
    {
        Http::fake(['discord.com/api/*' => Http::response(['id' => 'dm-1'])]);
        RegistrationSettings::fake(['enabled' => true]);
        $form = Form::factory()->createQuietly(['is_public' => true]);
        $this->connectDiscord(['forms' => [['form_id' => $form->getKey(), 'invite' => true]]]);
        User::factory()->createQuietly(['discord_user_id' => 'newcomer']);

        DiscordFormService::sendDecision(Submission::factory()->createQuietly([
            'form_id' => $form->getKey(),
            'user_id' => null,
            'discord_sender_id' => 'newcomer',
        ]), true);

        Http::assertSent(fn (Request $request): bool => Str::endsWith($request->url(), 'channels/dm-1/messages')
            && $request['components'] === []);
    }

    public function test_leaving_a_server_keeps_the_forms_and_forgets_their_channels(): void
    {
        $settings = DiscordFormService::withoutServerDetails([
            'event_channel' => 'chan-1',
            'forms' => [['form_id' => 1, 'channel' => 'review-1']],
        ]);

        $this->assertSame(['forms' => [['form_id' => 1, 'channel' => null]]], $settings);
    }

    protected function offer(Form ...$forms): void
    {
        $this->connectDiscord(['forms' => collect($forms)->map(fn (Form $form): array => [
            'form_id' => $form->getKey(),
            'channel' => 'review-1',
            'approved_status' => Status::factory()->createQuietly()->getKey(),
            'declined_status' => Status::factory()->createQuietly()->getKey(),
        ])->all()]);
    }
}
