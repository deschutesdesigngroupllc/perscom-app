<?php

declare(strict_types=1);

namespace App\Services;

use App\Filament\App\Pages\Forms\Submit as SubmitForm;
use App\Filament\App\Resources\SubmissionResource;
use App\Filament\Public\Pages\Forms\Submit;
use App\Jobs\Tenant\PostDiscordSubmission;
use App\Jobs\Tenant\SendDiscordSubmissionDecision;
use App\Models\Enums\FieldType;
use App\Models\Field;
use App\Models\Form;
use App\Models\Status;
use App\Models\Submission;
use App\Models\User;
use App\Settings\IntegrationSettings;
use App\Settings\OrganizationSettings;
use App\Settings\RegistrationSettings;
use App\Support\Brand;
use App\Support\Discord\DiscordComponents;
use App\Support\Discord\DiscordEmbed;
use App\Support\Discord\DiscordModal;
use App\Support\TenantKey;
use App\Support\TenantUrl;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

use function in_array;
use function sprintf;

class DiscordFormService
{
    protected const array SUPPORTED_TYPES = [
        FieldType::FIELD_BOOLEAN,
        FieldType::FIELD_DATE,
        FieldType::FIELD_EMAIL,
        FieldType::FIELD_NUMBER,
        FieldType::FIELD_SELECT,
        FieldType::FIELD_TEXT,
        FieldType::FIELD_TEXTAREA,
    ];

    /**
     * Get the forms offered in Discord that the person may fill out.
     *
     * Public forms are open to anyone in the server; others need a member.
     *
     * @return Collection<int, Form>
     */
    public static function available(?User $member): Collection
    {
        return self::offered()
            ->filter(fn (Form $form): bool => self::canFill($form, $member))
            ->values();
    }

    /**
     * Get a form offered in Discord, whether or not the person may fill it out.
     */
    public static function find(int|string|null $formId): ?Form
    {
        return self::offered()->first(fn (Form $form): bool => (string) $form->getKey() === (string) $formId);
    }

    /**
     * Determine whether the person may fill out the form.
     *
     * The member must be signed in, since their access to the web page decides.
     */
    public static function canFill(Form $form, ?User $member): bool
    {
        if ($form->is_public) {
            return true;
        }

        Filament::setCurrentPanel('app');

        return $member instanceof User && SubmitForm::canAccess();
    }

    /**
     * Determine whether Discord can show every question on the form.
     */
    public static function fitsInDiscord(Form $form): bool
    {
        $fields = self::fields($form);

        return $fields->isNotEmpty()
            && $fields->count() <= DiscordModal::INPUT_LIMIT
            && $fields->every(fn (Field $field): bool => in_array($field->type, self::SUPPORTED_TYPES, true)
                && Str::length($field->name) <= DiscordModal::LABEL_LIMIT
                && ($field->type !== FieldType::FIELD_SELECT || self::selectFits($field)));
    }

    /**
     * Build the pop-up form.
     *
     * @return array{custom_id: string, title: string, components: array<int, array<string, mixed>>}
     */
    public static function modal(Form $form): array
    {
        return self::fields($form)
            ->reduce(
                fn (DiscordModal $modal, Field $field): DiscordModal => self::addInput($modal, $field),
                DiscordModal::make(sprintf('form:%d', $form->getKey()), $form->name),
            )
            ->toArray();
    }

    /**
     * Save the pop-up's answers as a submission.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException when an answer does not meet the form's rules
     */
    public static function submit(Form $form, array $payload, ?User $member): Submission
    {
        $discordId = (string) data_get($payload, 'member.user.id');
        $limiter = TenantKey::make('discord-form', $discordId);

        if (! RateLimiter::attempt($limiter, Submit::SUBMISSIONS_PER_MINUTE, fn (): bool => true)) {
            throw ValidationException::withMessages(
                ['form' => 'You have sent several forms already. Please wait a minute and try again.'],
            );
        }

        $answers = self::answers($form, $payload);

        Validator::make(
            $answers,
            self::rules($form),
            attributes: self::fields($form)->pluck('name', 'key')->all(),
        )->validate();

        return Submission::query()->create([
            ...$answers,
            'form_id' => $form->getKey(),
            'user_id' => $member?->getKey(),
            'discord_sender_id' => $discordId,
            'discord_sender_name' => data_get($payload, 'member.user.username'),
        ]);
    }

    public static function url(Form $form): string
    {
        return TenantUrl::to($form->is_public
            ? route('filament.public.pages.forms.{slug}', ['slug' => $form->slug], absolute: false)
            : SubmitForm::getUrl(['record' => $form], isAbsolute: false, panel: 'app'));
    }

    /**
     * Describe the form to someone before they start it.
     */
    public static function introduction(Form $form): string
    {
        return collect([$form->description, $form->instructions])
            ->filter()
            ->map(fn (string $html): string => DiscordEmbed::markdown($html))
            ->implode("\n\n");
    }

    /**
     * Queue the submission for review when its form has a review channel.
     */
    public static function queueForReview(Submission $submission): void
    {
        if (filled(self::option($submission->form_id, 'channel'))) {
            dispatch(new PostDiscordSubmission($submission));
        }
    }

    /**
     * Post the submission to its form's review channel.
     *
     * @throws ConnectionException when Discord cannot be reached
     * @throws RuntimeException when Discord does not accept the post
     */
    public static function postForReview(Submission $submission): void
    {
        $channel = (string) self::option($submission->form_id, 'channel');

        if (blank($channel)) {
            return;
        }

        $messageId = DiscordService::postMessage($channel, self::reviewMessage($submission));

        if ($messageId === null) {
            throw new RuntimeException(
                sprintf('Discord did not accept the review post for submission %d.', $submission->getKey()),
            );
        }

        Cache::put(
            self::reviewPostKey($submission),
            ['channel' => $channel, 'message' => $messageId],
            now()->addYear(),
        );
    }

    /**
     * Build the review post, with decision buttons until a decision is made.
     *
     * @return array<string, mixed>
     */
    public static function reviewMessage(Submission $submission, ?string $decidedBy = null): array
    {
        $decision = self::decision($submission);

        $embed = DiscordEmbed::make()
            ->title((string) $submission->form?->name)
            ->color(match ($decision) {
                true => '#16A34A',
                false => '#DC2626',
                default => Brand::PRIMARY_HEX,
            })
            ->field('Submitted By', self::submitter($submission), inline: false)
            ->field('Decision', $decision === null ? null : collect([
                Status::query()->whereKey(
                    self::option($submission->form_id, $decision ? 'approved_status' : 'declined_status'),
                )->value('name'),
                filled($decidedBy) ? sprintf('by %s', $decidedBy) : null,
            ])->filter()->implode(' '), inline: false);

        self::reviewableFields($submission)->each(fn (Field $field): DiscordEmbed => $embed->field(
            $field->name,
            self::answer($field, $submission->getAttribute($field->key)),
            inline: false,
        ));

        return [
            'embeds' => [$embed->toArray()],
            'components' => DiscordComponents::rows(collect([
                $decision === null && filled(self::option($submission->form_id, 'approved_status'))
                    ? DiscordComponents::button(
                        'Approve',
                        sprintf('submission:approve:%d', $submission->getKey()),
                        DiscordComponents::SUCCESS,
                    )
                    : null,
                $decision === null && filled(self::option($submission->form_id, 'declined_status'))
                    ? DiscordComponents::button(
                        'Decline',
                        sprintf('submission:decline:%d', $submission->getKey()),
                        DiscordComponents::DANGER,
                    )
                    : null,
                DiscordComponents::link('Open in PERSCOM', TenantUrl::to(
                    SubmissionResource::getUrl('view', ['record' => $submission], isAbsolute: false, panel: 'app'),
                )),
            ])->filter()->values()->all()),
            'allowed_mentions' => ['parse' => []],
        ];
    }

    /**
     * Record the decision, returning false when one was already made.
     */
    public static function decide(Submission $submission, bool $approve, User $reviewer): bool
    {
        $statusId = self::option($submission->form_id, $approve ? 'approved_status' : 'declined_status');

        if (blank($statusId) || Status::query()->whereKey($statusId)->doesntExist()) {
            return false;
        }

        $lock = TenantKey::make('discord-submission-decision', $submission->getKey());

        return (bool) Cache::lock($lock, 10)->get(function () use ($submission, $approve, $reviewer, $statusId): bool {
            if (self::decision($submission) !== null) {
                return false;
            }

            return self::recordStatus(
                $submission,
                (int) $statusId,
                sprintf('%s in Discord by %s.', $approve ? 'Approved' : 'Declined', $reviewer->name),
            );
        });
    }

    /**
     * Give the submission a status chosen in PERSCOM.
     *
     * A status that approves or declines it also redraws its review post in Discord.
     */
    public static function changeStatus(Submission $submission, int $statusId, ?string $text, ?User $reviewer): void
    {
        if (self::recordStatus($submission, $statusId, $text)) {
            rescue(function () use ($submission, $reviewer): void {
                self::redrawReviewPost($submission, $reviewer?->display_name);
            });
        }
    }

    /**
     * Send the decision to whoever submitted the form.
     *
     * @throws ConnectionException when Discord cannot be reached
     */
    public static function sendDecision(Submission $submission, bool $approved): void
    {
        $member = User::query()->find($submission->user_id) ?? self::linkedMember($submission->discord_sender_id);
        $discordId = $submission->discord_sender_id ?? $member?->discord_user_id;

        if (blank($discordId)) {
            return;
        }

        $organization = (string) SettingsService::get(OrganizationSettings::class, 'name', config('app.name'));
        $canRegister = $approved
            && ! $member instanceof User
            && (bool) self::option($submission->form_id, 'invite')
            && RegistrationSettings::isOpen();

        DiscordService::sendDirectMessage((string) $discordId, [
            'content' => collect([
                sprintf(
                    'Your **%s** submission to **%s** was %s.',
                    $submission->form?->name,
                    $organization,
                    $approved ? 'approved' : 'declined',
                ),
                $canRegister ? 'Create your account with Discord to finish joining.' : null,
            ])->filter()->implode(' '),
            'components' => $canRegister
                ? DiscordComponents::rows([DiscordComponents::link(
                    'Create Your Account',
                    TenantUrl::to(route('filament.app.auth.register', absolute: false)),
                )])
                : [],
            'allowed_mentions' => ['parse' => []],
        ]);
    }

    /**
     * Drop the settings that only make sense in the server being left.
     *
     * @param  array<string, mixed>  $discordSettings
     * @return array<string, mixed>
     */
    public static function withoutServerDetails(array $discordSettings): array
    {
        return collect(Arr::except($discordSettings, [
            'discord_server',
            'discord_server_name',
            'discord_channel',
            'event_channel',
            'channel_routes',
            'managed_roles',
        ]))
            ->when(
                filled(data_get($discordSettings, 'forms')),
                fn (Collection $settings): Collection => $settings->put('forms', collect(
                    (array) data_get($discordSettings, 'forms'),
                )
                    ->map(fn (array $form): array => [...$form, 'channel' => null])
                    ->all()),
            )
            ->all();
    }

    /**
     * Add the status, telling the person when it changes the decision.
     */
    protected static function recordStatus(Submission $submission, int $statusId, ?string $text): bool
    {
        $previous = self::decision($submission);
        $submission->statuses()->attach($statusId, ['text' => $text]);
        $decision = self::decision($submission);

        if ($decision === null || $decision === $previous) {
            return false;
        }

        dispatch(new SendDiscordSubmissionDecision($submission, $decision));

        return true;
    }

    /**
     * Update the submission's review post when it is in the current channel.
     *
     * @throws ConnectionException when Discord cannot be reached
     */
    protected static function redrawReviewPost(Submission $submission, ?string $decidedBy): void
    {
        $post = Cache::get(self::reviewPostKey($submission));
        $channel = (string) self::option($submission->form_id, 'channel');

        if (filled($channel) && data_get($post, 'channel') === $channel) {
            DiscordService::updateMessage(
                $channel,
                (string) data_get($post, 'message'),
                self::reviewMessage($submission, $decidedBy),
            );
        }
    }

    protected static function reviewPostKey(Submission $submission): string
    {
        return TenantKey::make('discord-review-post', $submission->getKey());
    }

    /**
     * Find the member who has linked the Discord account since submitting.
     */
    protected static function linkedMember(?string $discordId): ?User
    {
        return filled($discordId) ? User::query()->linkedToDiscord($discordId)->first() : null;
    }

    /**
     * Get whether the submission was last approved, or null while it waits.
     */
    protected static function decision(Submission $submission): ?bool
    {
        $statusId = $submission->statuses()->reorder('model_has_statuses.id', 'desc')->whereKey(collect([
            self::option($submission->form_id, 'approved_status'),
            self::option($submission->form_id, 'declined_status'),
        ])->filter()->all())->value('statuses.id');

        return filled($statusId) ? (string) $statusId === (string) self::option(
            $submission->form_id,
            'approved_status',
        ) : null;
    }

    protected static function submitter(Submission $submission): string
    {
        $member = User::query()->find($submission->user_id);

        return collect([
            $member?->display_name,
            filled($submission->discord_sender_id) ? sprintf('<@%s>', $submission->discord_sender_id) : null,
        ])->filter()->implode(' · ') ?: 'Submitted from the web';
    }

    /**
     * Get the questions whose answers a reviewer sees.
     *
     * @return Collection<int, Field>
     */
    protected static function reviewableFields(Submission $submission): Collection
    {
        return collect($submission->form?->fields)
            ->reject(
                fn (Field $field): bool => in_array(
                    $field->type,
                    [FieldType::COMPONENT_TEXT, FieldType::FIELD_PASSWORD],
                    true,
                ),
            )
            ->take(DiscordEmbed::FIELD_COUNT_LIMIT - 2)
            ->values();
    }

    protected static function answer(Field $field, mixed $value): string
    {
        return match (true) {
            $field->type === FieldType::FIELD_BOOLEAN && $value => $field->true_value ?? 'Yes',
            $field->type === FieldType::FIELD_BOOLEAN => $field->false_value ?? 'No',
            blank($value) => 'No answer',
            $field->type === FieldType::FIELD_FILE => 'Open in PERSCOM to view this file.',
            $field->type === FieldType::FIELD_SELECT => (string) data_get(
                $field->options->getArrayCopy(),
                (string) $value,
                $value,
            ),
            default => (string) $value,
        };
    }

    /**
     * Get the questions the person is asked.
     *
     * @return Collection<int, Field>
     */
    protected static function fields(Form $form): Collection
    {
        return collect($form->fields)->reject(fn (Field $field): bool => (bool) $field->hidden)->values();
    }

    protected static function selectFits(Field $field): bool
    {
        $options = collect($field->options->getArrayCopy());

        return $options->isNotEmpty()
            && $options->count() <= DiscordModal::OPTION_LIMIT
            && $options->every(fn (mixed $label, int|string $value): bool => filled($label)
                && filled((string) $value)
                && Str::length((string) $label) <= DiscordModal::OPTION_LENGTH_LIMIT
                && Str::length((string) $value) <= DiscordModal::OPTION_LENGTH_LIMIT);
    }

    /**
     * Add the question to the pop-up.
     */
    protected static function addInput(DiscordModal $modal, Field $field): DiscordModal
    {
        $id = sprintf('field:%d', $field->getKey());
        $required = (bool) $field->required;

        return match ($field->type) {
            FieldType::FIELD_BOOLEAN => $modal->select($id, $field->name, [
                '1' => $field->true_value ?? 'Yes',
                '0' => $field->false_value ?? 'No',
            ], $required, $field->help),
            FieldType::FIELD_SELECT => $modal->select(
                $id,
                $field->name,
                $field->options->getArrayCopy(),
                $required,
                $field->help,
            ),
            default => $modal->text(
                id: $id,
                label: $field->name,
                required: $required,
                multiline: $field->type === FieldType::FIELD_TEXTAREA,
                help: $field->help,
                placeholder: $field->type === FieldType::FIELD_DATE ? 'YYYY-MM-DD' : $field->placeholder,
            ),
        };
    }

    /**
     * Read the answers out of the pop-up, keyed by field key.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function answers(Form $form, array $payload): array
    {
        $given = DiscordModal::answers($payload);

        return self::fields($form)->mapWithKeys(function (Field $field) use ($given): array {
            $value = $given->get(sprintf('field:%d', $field->getKey()));

            return [
                $field->key => $field->type === FieldType::FIELD_BOOLEAN && $value !== null ? $value === '1' : $value,
            ];
        })->all();
    }

    /**
     * Build the form's own rules plus what each question type accepts.
     *
     * @return array<string, array<int, mixed>>
     */
    protected static function rules(Form $form): array
    {
        return self::fields($form)->mapWithKeys(fn (Field $field): array => [
            $field->key => collect([$field->required ? null : 'nullable'])
                ->merge(Str::of((string) $field->validation_rules)->explode('|'))
                ->push(match ($field->type) {
                    FieldType::FIELD_DATE => 'date_format:Y-m-d',
                    FieldType::FIELD_EMAIL => 'email',
                    FieldType::FIELD_NUMBER => 'numeric',
                    FieldType::FIELD_SELECT => Rule::in(
                        collect($field->options->getArrayCopy())->keys()->map(
                            fn (int|string $key): string => (string) $key,
                        )->all(),
                    ),
                    default => null,
                })
                ->filter()
                ->values()
                ->all(),
        ])->all();
    }

    /**
     * Get the forms set up to be offered in Discord.
     *
     * @return Collection<int, Form>
     */
    protected static function offered(): Collection
    {
        return Form::query()->whereKey(self::options()->pluck('form_id')->all())->orderBy('name')->get()->toBase();
    }

    /**
     * Read how a form is set up in Discord.
     */
    protected static function option(int|string|null $formId, string $key): mixed
    {
        return data_get(self::options()->first(
            fn (array $form): bool => (string) data_get($form, 'form_id') === (string) $formId,
        ), $key);
    }

    /**
     * Get how each offered form is set up.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected static function options(): Collection
    {
        /** @var IntegrationSettings $settings */
        $settings = resolve(IntegrationSettings::class);

        return data_get($settings->discord_settings, 'discord_enabled')
            ? collect((array) data_get($settings->discord_settings, 'forms'))
                ->filter(fn (array $form): bool => filled(data_get($form, 'form_id')))
                ->values()
            : collect();
    }
}
