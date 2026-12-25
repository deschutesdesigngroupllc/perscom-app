<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\Integrations\Pages;

use App\Actions\Integrations\DisconnectDiscordServer;
use App\Actions\Integrations\DisconnectSlackWorkspace;
use App\Exceptions\DiscordRateLimitException;
use App\Filament\App\Clusters\Integrations;
use App\Jobs\Tenant\SyncDiscordMember;
use App\Models\Enums\DiscordPostType;
use App\Models\Enums\DiscordRoleType;
use App\Models\Form;
use App\Models\Status;
use App\Models\Unit;
use App\Models\User;
use App\Services\DiscordService;
use App\Services\SlackService;
use App\Services\TwilioService;
use App\Settings\IntegrationSettings;
use BackedEnum;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use UnitEnum;

use function in_array;

class ConnectedServices extends SettingsPage
{
    protected static ?string $cluster = Integrations::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|UnitEnum|null $navigationGroup = 'Services';

    protected static ?string $navigationLabel = 'Connected Services';

    protected static ?string $title = 'Connected Services';

    protected static ?string $slug = 'services';

    protected static ?int $navigationSort = 1;

    protected static string $settings = IntegrationSettings::class;

    protected ?string $subheading = 'Connect Discord, Slack, single sign-on and SMS to PERSCOM.';

    protected bool $shouldSyncDiscordMembers = false;

    public static function canAccess(): bool
    {
        return parent::canAccess()
            && Auth::user()->hasRole(Utils::getSuperAdminName())
            && ! App::isDemo();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Discord')
                            ->icon('fab-discord')
                            ->visible(fn (): bool => DiscordService::isConfigured())
                            ->schema([
                                TextEntry::make('discord_connection')
                                    ->label('Server')
                                    ->state(fn (): string => $this->discordServerName() ?? 'Not connected')
                                    ->badge()
                                    ->color(fn (): string => filled($this->discordServerName()) ? 'success' : 'gray')
                                    ->icon(fn (): Heroicon => filled($this->discordServerName())
                                        ? Heroicon::CheckCircle
                                        : Heroicon::MinusCircle)
                                    ->helperText('Connecting adds the PERSCOM bot to your community server. You will need the Manage Server permission in Discord.')
                                    ->afterContent([
                                        Action::make('connectDiscord')
                                            ->button()
                                            ->extraAttributes(['class' => 'whitespace-nowrap'])
                                            ->label(fn (): string => filled($this->discordServerName()) ? 'Change Server' : 'Connect Server')
                                            ->icon('fab-discord')
                                            ->color(fn (): string => filled($this->discordServerName()) ? 'gray' : 'primary')
                                            ->url(fn (): string => route('app.integrations.install', ['provider' => 'discord'])),
                                        Action::make('disconnectDiscord')
                                            ->label('Disconnect')
                                            ->color('danger')
                                            ->link()
                                            ->visible(fn (): bool => filled($this->discordServerName()))
                                            ->requiresConfirmation()
                                            ->modalHeading('Disconnect Discord')
                                            ->modalDescription('The PERSCOM bot will leave your server and Discord notifications, commands and role sync will stop.')
                                            ->action(function (): void {
                                                DisconnectDiscordServer::handle();

                                                $this->fillForm();
                                            }),
                                    ]),
                                Toggle::make('discord_settings.discord_enabled')
                                    ->live()
                                    ->visible(fn (): bool => filled($this->discordServerName()))
                                    ->helperText('Enable Discord notifications system wide.')
                                    ->label('Notifications'),
                                Select::make('discord_settings.discord_channel')
                                    ->visible(fn (Get $get): bool => filled($this->discordServerName()) && $get('discord_settings.discord_enabled'))
                                    ->label('Channel')
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): Collection => $this->discordChannels())
                                    ->helperText('Select the channel the notifications will be posted to.'),
                                Toggle::make('discord_settings.sync_roles')
                                    ->label('Sync Rank & Unit Roles')
                                    ->visible(fn (): bool => filled($this->discordServerName()))
                                    ->helperText('Give linked members a Discord role for their rank and unit, and swap it automatically when they are promoted or reassigned. PERSCOM only changes the roles it creates.'),
                                Toggle::make('discord_settings.sync_nicknames')
                                    ->label('Sync Nicknames')
                                    ->visible(fn (): bool => filled($this->discordServerName()))
                                    ->helperText('Set linked members\' server nicknames to their rank and name, such as "SGT Jane Doe". Discord does not allow bots to rename the server owner.'),
                                CheckboxList::make('discord_settings.sync_role_types')
                                    ->label('Additional Roles')
                                    ->visible(
                                        fn (Get $get): bool => filled($this->discordServerName()) && $get->boolean(
                                            'discord_settings.sync_roles',
                                        ),
                                    )
                                    ->options(
                                        collect(DiscordRoleType::cases())->mapWithKeys(
                                            fn (DiscordRoleType $type): array => [
                                                $type->value => $type->getLabel(),
                                            ],
                                        )->all(),
                                    )
                                    ->columns(2)
                                    ->helperText(
                                        'Give members a role for each of these, too.',
                                    ),
                                $this->discordEventsSection(),
                                $this->discordFormsSection(),
                                $this->discordNewsSection(),
                                TextEntry::make('discord_commands')
                                    ->label('Slash Commands')
                                    ->visible(fn (): bool => filled($this->discordServerName()))
                                    ->state('/profile · /roster · /events · /rsvp · /form · /link')
                                    ->fontFamily('mono')
                                    ->helperText('Members who link Discord from their profile can use these commands in your server with their PERSCOM permissions.'),
                            ]),
                        Tab::make('Slack')
                            ->icon('fab-slack')
                            ->visible(fn (): bool => SlackService::isConfigured())
                            ->schema([
                                TextEntry::make('slack_connection')
                                    ->label('Workspace')
                                    ->state(fn (): string => $this->slackWorkspaceName() ?? 'Not connected')
                                    ->badge()
                                    ->color(fn (): string => filled($this->slackWorkspaceName()) ? 'success' : 'gray')
                                    ->icon(fn (): Heroicon => filled($this->slackWorkspaceName())
                                        ? Heroicon::CheckCircle
                                        : Heroicon::MinusCircle)
                                    ->helperText('Connect your Slack workspace to post organization-wide notifications, messages and event reminders to a channel.')
                                    ->afterContent([
                                        Action::make('connectSlack')
                                            ->button()
                                            ->extraAttributes(['class' => 'whitespace-nowrap'])
                                            ->label(fn (): string => filled($this->slackWorkspaceName()) ? 'Reconnect' : 'Connect Workspace')
                                            ->icon('fab-slack')
                                            ->color(fn (): string => filled($this->slackWorkspaceName()) ? 'gray' : 'primary')
                                            ->url(fn (): string => route('app.integrations.install', ['provider' => 'slack'])),
                                        Action::make('disconnectSlack')
                                            ->label('Disconnect')
                                            ->color('danger')
                                            ->link()
                                            ->visible(fn (): bool => filled($this->slackWorkspaceName()))
                                            ->requiresConfirmation()
                                            ->modalHeading('Disconnect Slack')
                                            ->modalDescription('PERSCOM will stop posting to Slack and its access to your workspace will be revoked.')
                                            ->action(function (): void {
                                                DisconnectSlackWorkspace::handle();

                                                $this->fillForm();
                                            }),
                                    ]),
                                Toggle::make('slack_settings.slack_enabled')
                                    ->live()
                                    ->visible(fn (): bool => filled($this->slackWorkspaceName()))
                                    ->helperText('Enable Slack notifications system wide.')
                                    ->label('Notifications'),
                                Select::make('slack_settings.slack_channel')
                                    ->visible(fn (Get $get): bool => filled($this->slackWorkspaceName()) && $get('slack_settings.slack_enabled'))
                                    ->label('Channel')
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): array => SlackService::channels())
                                    ->helperText('Select the channel the notifications will be posted to. Then choose Slack as a channel on messages, events and record notifications.'),
                            ]),
                        Tab::make('Single Sign-On (SSO)')
                            ->icon(Heroicon::OutlinedKey)
                            ->schema([
                                TextInput::make('single_sign_on_key')
                                    ->label('SSO Key')
                                    ->disabled()
                                    ->helperText('Use this Single Sign-On Key to sign JWT access tokens and access PERSCOM resources on the fly through the PERSCOM API.')
                                    ->suffixAction(fn (): Action => Action::make('regenerate')
                                        ->icon(Heroicon::OutlinedArrowPath)
                                        ->successNotificationTitle('The SSO key has been successfully regenerated.')
                                        ->requiresConfirmation()
                                        ->modalHeading('Regenerate SSO Key')
                                        ->modalDescription('Are you sure you want to regenerate the SSO key? Any previous JWT access tokens signed with the existing SSO key will be invalid.')
                                        ->action(function (Action $action): void {
                                            $settings = resolve(IntegrationSettings::class);
                                            $settings->single_sign_on_key = Str::random(40);
                                            $settings->save();

                                            $action->success();

                                            $this->fillForm();
                                        })),
                            ]),
                        Tab::make('SMS')
                            ->icon(Heroicon::OutlinedPhone)
                            ->visible(fn (): bool => filled(config('services.twilio.auth_token')) && filled(config('services.twilio.sid')))
                            ->schema([
                                Toggle::make('sms_settings.sms_enabled')
                                    ->live()
                                    ->helperText("Enable SMS notifications system wide. Text messages will be sent to a user's phone number if they have one on file.")
                                    ->label('Enabled'),
                                TextEntry::make('attempts')
                                    ->visible(fn (Get $get): bool => $get('sms_settings.sms_enabled'))
                                    ->label('Daily SMS Limit')
                                    ->helperText('Each account is limited to a daily limit of SMS text messages. To increase your rate, please reach out to support.')
                                    ->getStateUsing(function (): string {
                                        /** @var TwilioService $service */
                                        $service = resolve(TwilioService::class);

                                        $attempts = $service->limiter->attempts('sms') ?? 0;

                                        return $attempts.' / 50';
                                    }),
                            ]),
                    ]),
            ]);
    }

    /**
     * Connection details are written by the install flow, not the form, so keep them when the form
     * is saved.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var IntegrationSettings $settings */
        $settings = resolve(IntegrationSettings::class);

        $this->shouldSyncDiscordMembers = $this->turnsOnDiscordSync($data, $settings->discord_settings ?? []);

        $data['discord_settings'] = [
            ...$settings->discord_settings ?? [],
            ...(array) data_get($data, 'discord_settings', []),
            ...Arr::only($settings->discord_settings ?? [], ['discord_server', 'discord_server_name', 'managed_roles']),
        ];

        $data['slack_settings'] = [
            ...(array) data_get($data, 'slack_settings', []),
            ...Arr::only($settings->slack_settings ?? [], ['team_id', 'team_name', 'bot_token']),
        ];

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->shouldSyncDiscordMembers) {
            User::query()
                ->whereNotNull('discord_user_id')
                ->pluck('id')
                ->each(fn (int $id): PendingDispatch => dispatch(new SyncDiscordMember($id)));
        }
    }

    /**
     * Determine whether saving starts a sync or changes which roles it gives.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $current
     */
    protected function turnsOnDiscordSync(array $data, array $current): bool
    {
        $new = (array) data_get($data, 'discord_settings', []);

        $turnedOn = collect(['sync_roles', 'sync_nicknames'])
            ->contains(fn (string $key): bool => data_get($new, $key) && ! data_get($current, $key));

        $types = fn (array $settings): array => collect((array) data_get($settings, 'sync_role_types'))
            ->sort()
            ->values()
            ->all();

        return $turnedOn || (data_get($new, 'sync_roles') && $types($new) !== $types($current));
    }

    protected function discordEventsSection(): Section
    {
        return Section::make('Events')
            ->compact()
            ->visible(fn (Get $get): bool => $this->usesDiscord($get))
            ->description('Let members RSVP and check in without leaving Discord.')
            ->schema([
                $this->channelSelect('discord_settings.event_channel')
                    ->label('Events Channel')
                    ->placeholder('Do not post events')
                    ->helperText(
                        'Each event date is posted here a week ahead with RSVP and check-in buttons. '
.'Anyone who can read this channel sees who is going.',
                    ),
                Toggle::make('discord_settings.sync_events')
                    ->label('Add to Server Events')
                    ->helperText(
                        "Also list events in Discord's own Events tab. If they do not appear, "
.'select Change Server and approve the bot again.',
                    ),
            ]);
    }

    protected function discordFormsSection(): Section
    {
        return Section::make('Forms')
            ->compact()
            ->visible(fn (Get $get): bool => $this->usesDiscord($get))
            ->description('Let people fill out forms in Discord with the /form command.')
            ->schema([
                Repeater::make('discord_settings.forms')
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->addActionLabel('Add Form')
                    ->schema([
                        Select::make('form_id')
                            ->label('Form')
                            ->live()
                            ->required()
                            ->distinct()
                            ->searchable()
                            ->options(
                                fn (): Collection => Form::query()->orderBy('name')->pluck('name', 'id'),
                            )
                            ->helperText(
                                'Anyone in the server can fill out a public form; other forms need a linked member. '
.'Forms of up to five short questions open inside Discord, and the rest open on the web.',
                            ),
                        $this->channelSelect('channel')
                            ->label('Review Channel')
                            ->placeholder('Do not post submissions')
                            ->helperText(
                                'Answers are posted here, so choose a channel only reviewers can read.',
                            ),
                        Select::make('approved_status')
                            ->label('Approved Status')
                            ->placeholder('No approve button')
                            ->options(fn (): Collection => Status::query()->pluck('name', 'id'))
                            ->helperText(
                                'The status a submission receives when a reviewer selects Approve.',
                            ),
                        Select::make('declined_status')
                            ->label('Declined Status')
                            ->different('approved_status')
                            ->placeholder('No decline button')
                            ->options(fn (): Collection => Status::query()->pluck('name', 'id'))
                            ->helperText(
                                'The status a submission receives when a reviewer selects Decline.',
                            ),
                        Toggle::make('invite')
                            ->label('Invite to Create an Account')
                            ->visible(fn (Get $get): bool => $get->filled('form_id')
                                && Form::query()
                                    ->whereKey($get->integer('form_id'))
                                    ->where('is_public', true)
                                    ->exists())
                            ->helperText(
                                'When a submission is approved, send the person a link to create their account. '
.'Use this for forms that people join with.',
                            ),
                    ]),
            ]);
    }

    protected function discordNewsSection(): Section
    {
        return Section::make('Recognition and News')
            ->compact()
            ->visible(fn (Get $get): bool => $this->usesDiscord($get))
            ->description(
                'Celebrate members and share news in the channels where people will see it.',
            )
            ->schema([
                Repeater::make('discord_settings.channel_routes')
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->addActionLabel('Add Channel')
                    ->schema([
                        $this->channelSelect('channel')
                            ->required()
                            ->helperText('Where to post.'),
                        ToggleButtons::make('types')
                            ->label('Posts')
                            ->multiple()
                            ->inline()
                            ->required()
                            ->options(
                                collect(DiscordPostType::cases())->mapWithKeys(
                                    fn (DiscordPostType $type): array => [
                                        $type->value => $type->getLabel(),
                                    ],
                                )->all(),
                            )
                            ->helperText('What to post here.'),
                        Select::make('unit_id')
                            ->label('Unit')
                            ->searchable()
                            ->placeholder('Everyone')
                            ->options(fn (): Collection => Unit::query()->pluck('name', 'id'))
                            ->helperText(
                                'Only post about members of this unit and the units beneath it. '
                                .'Announcements ignore the unit.',
                            ),
                    ]),
            ]);
    }

    protected function usesDiscord(Get $get): bool
    {
        return filled($this->discordServerName()) && $get->boolean('discord_settings.discord_enabled');
    }

    protected function channelSelect(string $name): Select
    {
        return Select::make($name)
            ->searchable()
            ->preload()
            ->options(fn (): Collection => $this->discordChannels());
    }

    /**
     * Get the connected server's text and announcement channels, by id.
     *
     * @return Collection<string, string>
     *
     * @throws ConnectionException when Discord cannot be reached
     * @throws DiscordRateLimitException when Discord refuses the request for being too frequent
     */
    protected function discordChannels(): Collection
    {
        $guildId = data_get(resolve(IntegrationSettings::class)->discord_settings, 'discord_server');

        return once(fn (): Collection => filled($guildId)
            ? collect(DiscordService::getChannels($guildId))
                ->filter(fn (array $channel): bool => in_array((int) data_get($channel, 'type'), [0, 5], true))
                ->mapWithKeys(
                    fn (array $channel): array => [
                        (string) data_get($channel, 'id') => (string) data_get($channel, 'name'),
                    ],
                )
            : collect());
    }

    protected function slackWorkspaceName(): ?string
    {
        $settings = resolve(IntegrationSettings::class)->slack_settings ?? [];

        return filled(data_get($settings, 'bot_token')) ? (string) (data_get($settings, 'team_name') ?: 'Slack') : null;
    }

    protected function discordServerName(): ?string
    {
        $settings = resolve(IntegrationSettings::class)->discord_settings ?? [];

        return filled(data_get($settings, 'discord_server'))
            ? (string) (data_get($settings, 'discord_server_name') ?: data_get($settings, 'discord_server'))
            : null;
    }
}
