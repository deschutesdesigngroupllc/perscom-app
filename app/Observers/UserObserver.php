<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Notifications\SendSms;
use App\Jobs\Tenant\RemoveDiscordRoles;
use App\Jobs\Tenant\SyncDiscordMember;
use App\Metrics\Metric;
use App\Metrics\UserCreationMetric;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\WebhookEvent;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\User\AccountApproved;
use App\Notifications\User\AdminApprovalRequired;
use App\Notifications\User\ApprovalRequired;
use App\Notifications\User\PasswordChanged;
use App\Services\DiscordRecognitionService;
use App\Services\DiscordRoleSyncService;
use App\Services\WebhookService;
use App\Settings\FieldSettings;
use App\Settings\PermissionSettings;
use App\Settings\RegistrationSettings;
use App\Traits\DispatchesAutomationEvents;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\Discord\Discord;

class UserObserver
{
    use DispatchesAutomationEvents;

    /**
     * The attributes a member's Discord roles and nickname are built from.
     */
    protected const array DISCORD_ATTRIBUTES = [
        'rank_id',
        'unit_id',
        'position_id',
        'specialty_id',
        'status_id',
        'name',
        'discord_user_id',
    ];

    public function created(User $user): void
    {
        /** @var PermissionSettings $permissionSettings */
        $permissionSettings = resolve(PermissionSettings::class);

        $user->assignRole($permissionSettings->default_roles);
        $user->givePermissionTo($permissionSettings->default_permissions);

        $this->initializeCustomFields($user);

        Webhook::query()->whereJsonContains('events', [WebhookEvent::USER_CREATED->value])->each(function (Webhook $webhook) use ($user): void {
            WebhookService::dispatch($webhook, WebhookEvent::USER_CREATED->value, $user);
        });

        $this->dispatchAutomationCreated($user, AutomationTrigger::USER_CREATED);

        /** @var RegistrationSettings $registrationSettings */
        $registrationSettings = resolve(RegistrationSettings::class);
        if ($registrationSettings->admin_approval_required && ! $user->approved) {
            $user->updateQuietly([
                'approved' => false,
            ]);

            Notification::send($user, new ApprovalRequired);
            Notification::send(User::role(Utils::getSuperAdminName())->get(), new AdminApprovalRequired($user));
        }

        $stored = $user->fresh();

        if ($stored instanceof User) {
            DiscordRecognitionService::queue($stored);
        }

        Metric::increment(UserCreationMetric::class);
    }

    public function updated(User $user): void
    {
        if ($user->isDirty('notes')) {
            $user->updateQuietly([
                'notes_updated_at' => now(),
            ]);
        }

        if ($user->isDirty('discord_user_id') && filled($user->discord_user_id) && blank($user->discord_private_channel_id)) {
            $privateChannelId = rescue(fn (): string => resolve(Discord::class)->getPrivateChannel($user->discord_user_id));

            if ($privateChannelId) {
                $user->forceFill([
                    'discord_private_channel_id' => $privateChannelId,
                ])->save();
            }
        }

        if ($user->isDirty(self::DISCORD_ATTRIBUTES)
            && filled($user->discord_user_id)
            && DiscordRoleSyncService::isEnabled()) {
            dispatch(new SyncDiscordMember($user->getKey()));
        }

        if ($user->isDirty('discord_user_id') && filled($user->getOriginal('discord_user_id'))) {
            RemoveDiscordRoles::dispatchFor((string) $user->getOriginal('discord_user_id'));
        }

        if ($user->isDirty('phone_number') && filled($user->phone_number)) {
            SendSms::handle(
                user: $user,
                message: 'Thank you for registering for PERSCOM notifications. You can reply STOP at anytime or remove your phone number from the account dashboard to stop receiving text messages.'
            );
        }

        if ($user->approved && $user->isDirty('approved')) {
            Notification::send($user, new AccountApproved);

            DiscordRecognitionService::queue($user);
        }

        if ($user->isDirty('password') && filled($user->getOriginal('password'))) {
            Notification::send($user, new PasswordChanged);
        }

        Webhook::query()->whereJsonContains('events', [WebhookEvent::USER_UPDATED->value])->each(function (Webhook $webhook) use ($user): void {
            WebhookService::dispatch($webhook, WebhookEvent::USER_UPDATED->value, $user);
        });

        $this->dispatchAutomationUpdated($user, AutomationTrigger::USER_UPDATED);
    }

    public function deleted(User $user): void
    {
        if (filled($user->discord_user_id)) {
            RemoveDiscordRoles::dispatchFor((string) $user->discord_user_id);
        }

        Webhook::query()->whereJsonContains('events', [WebhookEvent::USER_DELETED->value])->each(function (Webhook $webhook) use ($user): void {
            WebhookService::dispatch($webhook, WebhookEvent::USER_DELETED->value, $user);
        });

        $this->dispatchAutomationDeleted($user, AutomationTrigger::USER_DELETED);
    }

    protected function initializeCustomFields(User $user): void
    {
        /** @var FieldSettings $fieldSettings */
        $fieldSettings = resolve(FieldSettings::class);

        $fieldIds = $fieldSettings->users ?? [];
        if ($fieldIds === []) {
            return;
        }

        $user->fields()->sync($fieldIds);
    }
}
