<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Events\OccurrenceData;
use App\Exceptions\EventCheckInException;
use App\Exceptions\EventRegistrationException;
use App\Filament\App\Pages\Roster;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Event;
use App\Models\Form;
use App\Models\Submission;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Settings\IntegrationSettings;
use App\Settings\OrganizationSettings;
use App\Support\Brand;
use App\Support\Discord\DiscordComponents;
use App\Support\Discord\DiscordEmbed;
use App\Support\TenantUrl;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

use function in_array;
use function sprintf;

class DiscordInteractionService
{
    public const int TYPE_PING = 1;

    public const int TYPE_COMMAND = 2;

    public const int TYPE_COMPONENT = 3;

    public const int TYPE_AUTOCOMPLETE = 4;

    public const int TYPE_MODAL_SUBMIT = 5;

    public const int RESPONSE_PONG = 1;

    public const int RESPONSE_MESSAGE = 4;

    public const int RESPONSE_UPDATE = 7;

    public const int RESPONSE_AUTOCOMPLETE = 8;

    public const int RESPONSE_MODAL = 9;

    public const int FLAG_EPHEMERAL = 64;

    protected const string BRAND_COLOR = Brand::PRIMARY_HEX;

    protected const int UPCOMING_DAYS = 30;

    /**
     * The slash commands registered with Discord.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function commands(): array
    {
        return [
            [
                'name' => 'profile',
                'description' => 'Show a member’s PERSCOM service profile.',
                'contexts' => [0],
                'options' => [
                    ['type' => 6, 'name' => 'member', 'description' => 'The member to show. Defaults to you.', 'required' => false],
                ],
            ],
            [
                'name' => 'roster',
                'description' => 'Show your organization’s roster, or the members of one unit.',
                'contexts' => [0],
                'options' => [
                    ['type' => 3, 'name' => 'unit', 'description' => 'The unit to show.', 'required' => false, 'autocomplete' => true],
                ],
            ],
            [
                'name' => 'events',
                'description' => 'List upcoming events and your RSVP status.',
                'contexts' => [0],
            ],
            [
                'name' => 'rsvp',
                'description' => 'RSVP to an upcoming event.',
                'contexts' => [0],
                'options' => [
                    ['type' => 3, 'name' => 'event', 'description' => 'The event to RSVP to.', 'required' => true, 'autocomplete' => true],
                    ['type' => 3, 'name' => 'status', 'description' => 'Your RSVP. Defaults to going.', 'required' => false, 'choices' => [
                        ['name' => 'Going', 'value' => EventRegistrationStatus::GOING->value],
                        ['name' => 'Maybe', 'value' => EventRegistrationStatus::TENTATIVE->value],
                        ['name' => 'Not going', 'value' => EventRegistrationStatus::NOT_GOING->value],
                    ]],
                ],
            ],
            [
                'name' => 'form',
                'description' => 'Fill out one of the organization\'s forms.',
                'contexts' => [0],
                'options' => [[
                    'name' => 'name',
                    'description' => 'The form to fill out. Leave empty to see them all.',
                    'type' => 3,
                    'required' => false,
                    'autocomplete' => true,
                ]],
            ],
            [
                'name' => 'link',
                'description' => 'Link your Discord account to your PERSCOM account.',
                'contexts' => [0],
            ],
        ];
    }

    /**
     * Answer an interaction sent by Discord.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws JsonException when an event post cannot be encoded
     */
    public static function handle(array $payload): array
    {
        $type = (int) data_get($payload, 'type');

        if ($type === self::TYPE_PING) {
            return ['type' => self::RESPONSE_PONG];
        }

        $guildId = (string) data_get($payload, 'guild_id');

        if (blank($guildId)) {
            return self::reply('PERSCOM commands only work inside your organization’s Discord server.');
        }

        $initialized = self::initializeOrganization($guildId);

        if ($initialized === null) {
            return self::reply('This Discord server is not connected to a PERSCOM organization. An administrator can connect it from Settings → Integrations.');
        }

        try {
            return match ($type) {
                self::TYPE_COMMAND => self::command($payload),
                self::TYPE_COMPONENT => self::component($payload),
                self::TYPE_AUTOCOMPLETE => self::autocomplete($payload),
                self::TYPE_MODAL_SUBMIT => self::submitForm($payload),
                default => self::reply('That interaction is not supported.'),
            };
        } finally {
            Auth::forgetGuards();

            if ($initialized && tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    /**
     * Returns whether tenancy was initialized for the server, false when no initialization was needed,
     * or null when the server is not connected to an organization.
     */
    protected static function initializeOrganization(string $guildId): ?bool
    {
        if (config('tenancy.enabled')) {
            $tenant = Tenant::query()->where('discord_guild_id', $guildId)->first();

            if (! $tenant instanceof Tenant) {
                return null;
            }

            if (tenancy()->initialized && (string) tenant()?->getTenantKey() === (string) $tenant->getTenantKey()) {
                return false;
            }

            tenancy()->initialize($tenant);

            return true;
        }

        /** @var IntegrationSettings $settings */
        $settings = resolve(IntegrationSettings::class);

        return data_get($settings->discord_settings, 'discord_server') === $guildId ? false : null;
    }

    /**
     * Dispatch the slash command to its handler.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function command(array $payload): array
    {
        $invoker = self::invoker($payload);

        return match ((string) data_get($payload, 'data.name')) {
            'profile' => self::profile($payload, $invoker),
            'roster' => self::roster($payload, $invoker),
            'events' => self::events($invoker),
            'rsvp' => self::rsvp($payload, $invoker),
            'form' => self::form($invoker, self::option($payload, 'name')),
            'link' => self::link($invoker),
            default => self::reply('That command is not supported.'),
        };
    }

    /**
     * Dispatch the pressed button to its handler.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    protected static function component(array $payload): array
    {
        $invoker = self::invoker($payload);
        $arguments = Str::of((string) data_get($payload, 'data.custom_id'))->explode(':');

        return match ($arguments->shift()) {
            'rsvp' => self::rsvpButton($invoker, (string) $arguments->get(0), (string) $arguments->get(1)),
            'check-in' => self::checkInButton($invoker, (string) $arguments->get(0)),
            'form' => self::formButton($invoker, (string) $arguments->get(0), $arguments->get(1)),
            'submission' => self::decideSubmission($invoker, (string) $arguments->get(0), (string) $arguments->get(1)),
            default => self::reply('That button is not supported.'),
        };
    }

    /**
     * Introduce the chosen form, or list the forms when none was chosen.
     *
     * @return array<string, mixed>
     */
    protected static function form(?User $invoker, int|string|null $formId = null): array
    {
        $available = DiscordFormService::available($invoker);

        if (blank($formId) && $available->isEmpty()) {
            return self::reply($invoker instanceof User
                ? 'There are no forms to fill out in Discord right now.'
                : 'There are no forms open to everyone right now. Members can use /link to see theirs.');
        }

        if (blank($formId) && $available->count() > 1) {
            return self::reply('Which form would you like to fill out?', buttons: $available
                ->take(25)
                ->map(
                    fn (Form $form): array => DiscordComponents::button(
                        $form->name,
                        sprintf('form:show:%d', $form->getKey()),
                    ),
                )
                ->all());
        }

        $form = blank($formId) ? $available->first() : DiscordFormService::find($formId);

        if (! $form instanceof Form) {
            return self::reply('That form could not be found. Pick one from the suggestions.');
        }

        return DiscordFormService::canFill($form, $invoker) ? self::introduceForm($form) : self::notAllowed($invoker);
    }

    /**
     * Show what the form is for, with a way to start it.
     *
     * @return array<string, mixed>
     */
    protected static function introduceForm(Form $form): array
    {
        $embed = DiscordEmbed::make()
            ->title($form->name)
            ->color(self::BRAND_COLOR)
            ->description(DiscordFormService::introduction($form));

        return self::reply(embeds: [$embed->toArray()], buttons: collect([
            DiscordFormService::fitsInDiscord($form)
                ? DiscordComponents::button(
                    'Fill Out Here',
                    sprintf('form:open:%d', $form->getKey()),
                    DiscordComponents::SUCCESS,
                )
                : null,
            DiscordComponents::link('Fill Out on the Web', DiscordFormService::url($form)),
        ])->filter()->values()->all());
    }

    /**
     * Show the form a button names, or open it as a pop-up.
     *
     * @return array<string, mixed>
     */
    protected static function formButton(?User $invoker, string $action, int|string|null $formId): array
    {
        $form = DiscordFormService::find($formId);

        if ($action === 'open' && $form instanceof Form
            && DiscordFormService::canFill($form, $invoker) && DiscordFormService::fitsInDiscord($form)) {
            return ['type' => self::RESPONSE_MODAL, 'data' => DiscordFormService::modal($form)];
        }

        return self::form($invoker, (string) $formId);
    }

    /**
     * Save a completed pop-up form.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function submitForm(array $payload): array
    {
        $invoker = self::invoker($payload);
        $form = DiscordFormService::find(Str::after((string) data_get($payload, 'data.custom_id'), 'form:'));

        if (! $form instanceof Form) {
            return self::reply('This form is no longer open.');
        }

        if (! DiscordFormService::canFill($form, $invoker)) {
            return self::notAllowed($invoker);
        }

        try {
            DiscordFormService::submit($form, $payload, $invoker);
        } catch (ValidationException $validationException) {
            return self::reply(
                collect(
                    $validationException->errors(),
                )->flatten()->prepend('Your answers were not sent:')->implode("\n"),
                buttons: [DiscordComponents::button('Try Again', sprintf('form:open:%d', $form->getKey()))],
            );
        }

        return self::reply($form->success_message ?: 'Thanks. Your answers were received.');
    }

    /**
     * Record a reviewer's decision and redraw the review post.
     *
     * @return array<string, mixed>
     */
    protected static function decideSubmission(?User $invoker, string $decision, string $submissionId): array
    {
        $submission = Submission::query()->find($submissionId);

        if (! $submission instanceof Submission) {
            return self::reply('That submission could not be found.');
        }

        if (! $invoker instanceof User || ! $invoker->can('update', $submission)) {
            return self::notAllowed($invoker);
        }

        if (! in_array($decision, ['approve', 'decline'], true)
            || ! DiscordFormService::decide($submission, $decision === 'approve', $invoker)) {
            return self::reply('That decision could not be recorded. Someone may have already decided it.');
        }

        return [
            'type' => self::RESPONSE_UPDATE,
            'data' => DiscordFormService::reviewMessage($submission, $invoker->display_name),
        ];
    }

    /**
     * Show the member where to link their account.
     *
     * @return array<string, mixed>
     */
    protected static function link(?User $invoker): array
    {
        return $invoker instanceof User
            ? self::reply(sprintf('Your Discord account is linked to **%s**.', $invoker->name))
            : self::reply(
                'Sign in to PERSCOM, open the **Social** tab of your profile, and select **Connect Discord Account**.',
                buttons: [self::profileLink()],
            );
    }

    /**
     * Build the button that opens the member's own profile.
     *
     * @return array{type: int, style: int, label: string, url: string}
     */
    protected static function profileLink(): array
    {
        return DiscordComponents::link(
            'Open Your Profile',
            TenantUrl::to(route('filament.app.auth.profile', absolute: false)),
        );
    }

    /**
     * Record the RSVP and redraw the event post the button sits on.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    protected static function rsvpButton(?User $invoker, string $status, string $key): array
    {
        $respond = fn (OccurrenceData $occurrence, User $member): mixed => EventRegistrationService::respond(
            $occurrence,
            $member,
            EventRegistrationStatus::tryFrom($status) ?? throw EventRegistrationException::invalidResponse(),
        );

        return self::eventButton($invoker, $key, $respond);
    }

    /**
     * Check the member in and redraw the event post the button sits on.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    protected static function checkInButton(?User $invoker, string $key): array
    {
        return self::eventButton($invoker, $key, function (OccurrenceData $occurrence, User $member): void {
            if (! now()->isBetween(...EventAttendanceService::windowFor($occurrence))) {
                throw EventCheckInException::outsideWindow();
            }

            EventAttendanceService::checkIn($occurrence->event, $member);
        });
    }

    /**
     * Run a button's action on its event date and redraw the post.
     *
     * @param  Closure(OccurrenceData, User): mixed  $action
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    protected static function eventButton(?User $invoker, string $key, Closure $action): array
    {
        if (! $invoker instanceof User || ! $invoker->can('view', Event::class)) {
            return self::notAllowed($invoker);
        }

        $occurrence = self::viewableOccurrence($invoker, $key);

        if (! $occurrence instanceof OccurrenceData) {
            return self::reply('That event could not be found. It may have been moved or removed.');
        }

        try {
            $action($occurrence, $invoker);
        } catch (EventRegistrationException|EventCheckInException $exception) {
            return self::reply($exception->getMessage());
        }

        $occurrence = self::viewableOccurrence($invoker, $key) ?? $occurrence;
        $message = DiscordEventService::message($occurrence);
        DiscordEventService::markShown($occurrence, $message);

        return ['type' => self::RESPONSE_UPDATE, 'data' => $message];
    }

    /**
     * Find the occurrence a button belongs to, when the member may see it.
     */
    protected static function viewableOccurrence(User $member, string $key): ?OccurrenceData
    {
        [$eventId, $starts] = Str::of($key)->explode('|', 2)->pad(2, null)->all();

        $event = Event::query()->find($eventId);

        return $event instanceof Event && $member->can('view', $event) && is_numeric($starts)
            ? EventOccurrenceService::find($event, Date::createFromTimestamp((int) $starts, config('app.timezone')))
            : null;
    }

    /**
     * Reply with a member's service profile.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function profile(array $payload, ?User $invoker): array
    {
        $discordId = (string) (self::option($payload, 'member') ?? data_get($payload, 'member.user.id'));
        $member = User::query()->linkedToDiscord($discordId)->first();

        if (! $member instanceof User) {
            return self::reply('That Discord account is not linked to a member. Members can link Discord from their PERSCOM profile.');
        }

        $isPublic = ServiceProfileService::isPublic($member);
        $canView = $isPublic || ($invoker instanceof User && ($invoker->is($member) || $invoker->can('view', $member)));

        if (! $canView) {
            return self::reply('That member’s service profile is private.');
        }

        $profile = ServiceProfileService::build($member);

        $embed = DiscordEmbed::make()
            ->title($member->name)
            ->url($isPublic ? $profile->url : null)
            ->color(self::BRAND_COLOR)
            ->author($profile->showsRank ? $member->rank?->name : null)
            ->field('Position', $profile->showsAssignment ? $member->position?->name : null)
            ->field('Unit', $profile->showsAssignment ? $member->unit?->name : null)
            ->field('Specialty', $member->specialty?->name)
            ->field('Time in Service', $profile->timeInService)
            ->field('Time in Grade', $profile->showsRank ? $profile->timeInGrade : null)
            ->field('Awards', $profile->awards->isNotEmpty() ? $profile->awards->pluck('award.name')->unique()->take(8)->implode(', ') : null, inline: false)
            ->image($isPublic ? $profile->imageUrl : null)
            ->footer($profile->organization);

        return self::reply(embeds: [$embed->toArray()], ephemeral: ! $isPublic);
    }

    /**
     * Reply with the roster, or with the members of one unit.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function roster(array $payload, ?User $invoker): array
    {
        if (! $invoker instanceof User || ! self::canViewRoster($invoker)) {
            return self::notAllowed($invoker);
        }

        $unitId = self::option($payload, 'unit');
        $organization = (string) SettingsService::get(OrganizationSettings::class, 'name', config('app.name'));

        if (filled($unitId)) {
            $unit = Unit::query()->find($unitId);

            if (! $unit instanceof Unit) {
                return self::reply('That unit could not be found.');
            }

            $total = User::query()->where('unit_id', $unit->getKey())->count();
            $members = User::query()
                ->where('unit_id', $unit->getKey())
                ->orderForRoster()
                ->limit(25)
                ->get()
                ->load(['rank', 'position']);

            $lines = $members->map(fn (User $user): string => Str::trim(sprintf(
                '**%s %s**%s',
                $user->rank?->abbreviation,
                $user->name,
                filled($user->position?->name) ? ' — '.$user->position->name : '',
            )));

            $embed = DiscordEmbed::make()
                ->title($unit->name)
                ->color(self::BRAND_COLOR)
                ->description($lines->isEmpty() ? 'No members are assigned to this unit.' : $lines->implode("\n"))
                ->footer(sprintf(
                    $total > $members->count() ? '%1$s · %2$d %3$s · Showing the first %4$d' : '%1$s · %2$d %3$s',
                    $organization,
                    $total,
                    Str::plural('member', $total),
                    $members->count(),
                ));

            return self::reply(embeds: [$embed->toArray()]);
        }

        $units = Unit::query()
            ->withCount('users')
            ->orderBy('order')
            ->limit(25)
            ->get();

        $embed = DiscordEmbed::make()
            ->title(sprintf('%s Roster', $organization))
            ->color(self::BRAND_COLOR)
            ->description($units->isEmpty()
                ? 'No units have been created yet.'
                : $units->map(fn (Unit $unit): string => sprintf('**%s** · %d %s', $unit->name, $unit->users_count, Str::plural('member', (int) $unit->users_count)))->implode("\n"))
            ->footer('Use /roster unit:<name> to see a unit’s members.');

        return self::reply(embeds: [$embed->toArray()]);
    }

    /**
     * Reply with the upcoming events and the invoker's RSVPs.
     *
     * @return array<string, mixed>
     */
    protected static function events(?User $invoker): array
    {
        if (! $invoker instanceof User || ! $invoker->can('view', Event::class)) {
            return self::notAllowed($invoker);
        }

        $occurrences = self::upcomingOccurrences()
            ->filter(fn (OccurrenceData $occurrence): bool => $invoker->can('view', $occurrence->event))
            ->take(10)
            ->values();

        if ($occurrences->isEmpty()) {
            return self::reply('There are no upcoming events.');
        }

        $responses = EventCalendarService::responses($occurrences, $invoker);

        $embed = DiscordEmbed::make()
            ->title('Upcoming Events')
            ->color(self::BRAND_COLOR)
            ->footer('Use /rsvp to respond.');

        $occurrences->each(function (OccurrenceData $occurrence) use ($embed, $responses): void {
            $status = $responses->get($occurrence->key());

            $embed->field(
                $occurrence->event->name,
                collect([
                    sprintf('<t:%d:F>', $occurrence->starts->getTimestamp()),
                    $status instanceof EventRegistrationStatus ? 'Your RSVP: '.$status->getMemberLabel() : (EventRegistrationService::canRespond($occurrence) ? 'Not RSVP’d' : null),
                ])->filter()->implode("\n"),
                inline: false,
            );
        });

        return self::reply(embeds: [$embed->toArray()]);
    }

    /**
     * Record the invoker's RSVP to an event occurrence.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function rsvp(array $payload, ?User $invoker): array
    {
        if (! $invoker instanceof User || ! $invoker->can('view', Event::class)) {
            return self::notAllowed($invoker);
        }

        [$eventId, $starts] = Str::of((string) self::option($payload, 'event'))
            ->explode('|', 2)
            ->pad(2, null)
            ->all();

        $event = Event::query()->find($eventId);

        if (! $event instanceof Event || ! $invoker->can('view', $event)) {
            return self::reply('That event could not be found.');
        }

        $occurrence = self::rsvpOccurrence($event, $starts);

        if (! $occurrence instanceof OccurrenceData) {
            return self::reply(sprintf('%s has no upcoming dates to RSVP to.', $event->name));
        }

        $statusOption = self::option($payload, 'status');
        $status = filled($statusOption) ? EventRegistrationStatus::tryFrom((string) $statusOption) : EventRegistrationStatus::GOING;

        if (! $status instanceof EventRegistrationStatus) {
            return self::reply(EventRegistrationException::invalidResponse()->getMessage());
        }

        try {
            EventRegistrationService::respond($occurrence, $invoker, $status);
        } catch (EventRegistrationException $eventRegistrationException) {
            return self::reply($eventRegistrationException->getMessage());
        }

        return self::reply(sprintf(
            'You’re marked **%s** for **%s**%s.',
            Str::lower($status->getLabel()),
            $event->name,
            $event->repeats ? sprintf(' on <t:%d:F>', $occurrence->starts->getTimestamp()) : '',
        ));
    }

    /**
     * The occurrence an RSVP applies to: the one chosen from autocomplete, otherwise the event's
     * occurrence happening now or the next one to come.
     */
    protected static function rsvpOccurrence(Event $event, ?string $starts): ?OccurrenceData
    {
        if (filled($starts) && is_numeric($starts)) {
            return EventOccurrenceService::find($event, Date::createFromTimestamp((int) $starts, config('app.timezone')));
        }

        return EventOccurrenceService::around($event, now(), 1, 1)
            ->reject(fn (OccurrenceData $occurrence): bool => $occurrence->hasEnded())
            ->first();
    }

    /**
     * Suggest forms, units, or events for the focused command option.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected static function autocomplete(array $payload): array
    {
        $focused = collect((array) data_get($payload, 'data.options'))->firstWhere('focused', true);
        $search = (string) data_get($focused, 'value');
        $invoker = self::invoker($payload);

        $choices = match (true) {
            data_get($focused, 'name') === 'name' => DiscordFormService::available($invoker)
                ->filter(fn (Form $form): bool => blank($search)
                    || Str::contains($form->name, $search, ignoreCase: true))
                ->take(25)
                ->map(
                    fn (Form $form): array => [
                        'name' => Str::limit($form->name, 97),
                        'value' => (string) $form->getKey(),
                    ],
                ),
            ! $invoker instanceof User => collect(),
            data_get($focused, 'name') === 'unit' && self::canViewRoster($invoker) => Unit::query()
                ->when(filled($search), fn (Builder $query): Builder => $query->where('name', 'like', '%'.$search.'%'))
                ->orderBy('order')
                ->limit(25)
                ->get()
                ->map(fn (Unit $unit): array => ['name' => Str::limit($unit->name, 97), 'value' => (string) $unit->getKey()]),
            data_get($focused, 'name') === 'event' && $invoker->can('view', Event::class) => self::upcomingOccurrences($search)
                ->filter(fn (OccurrenceData $occurrence): bool => $invoker->can('view', $occurrence->event))
                ->take(25)
                ->map(fn (OccurrenceData $occurrence): array => [
                    'name' => Str::limit($occurrence->event->name.' · '.$occurrence->starts->format('M j'), 97),
                    'value' => $occurrence->key(),
                ]),
            default => collect(),
        };

        return [
            'type' => self::RESPONSE_AUTOCOMPLETE,
            'data' => ['choices' => $choices->values()->all()],
        ];
    }

    /**
     * The upcoming, uncancelled occurrences of one-time and repeating events, soonest first.
     *
     * @return Collection<int, OccurrenceData>
     */
    protected static function upcomingOccurrences(?string $search = null): Collection
    {
        $query = Event::query()->when(
            filled($search),
            fn (Builder $query): Builder => $query->where('name', 'like', '%'.$search.'%'),
        );

        return EventOccurrenceService::between(now(), now()->addDays(self::UPCOMING_DAYS), $query)
            ->reject(fn (OccurrenceData $occurrence): bool => $occurrence->isCancelled() || $occurrence->hasEnded())
            ->values();
    }

    /**
     * The PERSCOM member linked to the Discord account that used the command, signed in for the
     * duration of the interaction so policies and page permissions apply.
     *
     * @param  array<string, mixed>  $payload
     */
    protected static function invoker(array $payload): ?User
    {
        $discordId = (string) data_get($payload, 'member.user.id');

        $user = filled($discordId)
            ? User::query()->linkedToDiscord($discordId)->where('approved', true)->first()
            : null;

        if ($user instanceof User) {
            Auth::guard('web')->setUser($user);
        }

        return $user;
    }

    protected static function canViewRoster(User $user): bool
    {
        Filament::setCurrentPanel('app');

        return Roster::canAccess();
    }

    /**
     * Reply that the invoker may not use the command.
     *
     * @return array<string, mixed>
     */
    protected static function notAllowed(?User $invoker): array
    {
        return $invoker instanceof User
            ? self::reply('You do not have permission to do that in PERSCOM.')
            : self::reply(
                'Link your Discord account from your PERSCOM profile to do that.',
                buttons: [self::profileLink()],
            );
    }

    /**
     * Get the value of the named command option.
     *
     * @param  array<string, mixed>  $payload
     */
    protected static function option(array $payload, string $name): mixed
    {
        return data_get(collect((array) data_get($payload, 'data.options'))->firstWhere('name', $name), 'value');
    }

    /**
     * Replies are only visible to the person who used the command unless they are meant to be shared,
     * and never ping anyone.
     *
     * @param  array<int, array<string, mixed>>  $embeds
     * @param  array<int, array<string, mixed>>  $buttons
     * @return array<string, mixed>
     */
    protected static function reply(
        ?string $content = null,
        array $embeds = [],
        bool $ephemeral = true,
        array $buttons = [],
    ): array {
        return [
            'type' => self::RESPONSE_MESSAGE,
            'data' => collect([
                'content' => $content,
                'embeds' => $embeds,
                'components' => DiscordComponents::rows($buttons),
                'flags' => $ephemeral ? self::FLAG_EPHEMERAL : null,
                'allowed_mentions' => ['parse' => []],
            ])->filter(fn (mixed $value): bool => $value !== null && $value !== [])->all(),
        ];
    }
}
