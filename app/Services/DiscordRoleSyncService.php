<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\Tenant\SyncDiscordMember;
use App\Models\Enums\DiscordRoleType;
use App\Models\QualificationRecord;
use App\Models\User;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

use function in_array;
use function sprintf;

class DiscordRoleSyncService
{
    public static function isEnabled(): bool
    {
        $settings = self::settings();

        return filled(data_get($settings, 'discord_server'))
            && (data_get($settings, 'sync_roles') || data_get($settings, 'sync_nicknames'));
    }

    /**
     * Determine whether PERSCOM has given out roles in the connected server.
     */
    public static function hasManagedRoles(): bool
    {
        return filled(data_get(self::settings(), 'discord_server'))
            && filled(data_get(self::settings(), 'managed_roles'));
    }

    /**
     * Queue a sync for a linked member when sync is on.
     */
    public static function queue(?int $userId): void
    {
        if (self::isEnabled() && User::query()->whereKey($userId)->whereNotNull('discord_user_id')->exists()) {
            dispatch(new SyncDiscordMember((int) $userId));
        }
    }

    /**
     * Sync the member's Discord roles and nickname.
     *
     * @throws ConnectionException
     */
    public static function sync(User $user): void
    {
        $settings = self::settings();
        $guildId = (string) data_get($settings, 'discord_server');

        if (blank($guildId) || blank($user->discord_user_id)) {
            return;
        }

        $member = DiscordService::getMember($guildId, (string) $user->discord_user_id);

        if ($member === null) {
            return;
        }

        if (data_get($settings, 'sync_roles')) {
            self::syncRoles($user, $guildId, (array) data_get($member, 'roles', []));
        }

        if (data_get($settings, 'sync_nicknames')) {
            DiscordService::setNickname($guildId, (string) $user->discord_user_id, self::nickname($user));
        }
    }

    /**
     * Take back every PERSCOM role from an unlinked Discord account.
     *
     * @throws ConnectionException
     */
    public static function clear(string $discordUserId): void
    {
        $guildId = (string) data_get(self::settings(), 'discord_server');
        $managed = (array) data_get(self::settings(), 'managed_roles', []);

        if (blank($guildId) || blank($managed)) {
            return;
        }

        collect((array) data_get(DiscordService::getMember($guildId, $discordUserId), 'roles', []))
            ->intersect($managed)
            ->each(fn (string $roleId): bool => DiscordService::removeMemberRole($guildId, $discordUserId, $roleId));
    }

    public static function nickname(User $user): string
    {
        return Str::trim(sprintf('%s %s', $user->rank?->abbreviation, $user->name));
    }

    /**
     * Add the member's desired roles and remove stale managed ones.
     *
     * @param  array<int, string>  $currentRoleIds
     *
     * @throws ConnectionException
     */
    protected static function syncRoles(User $user, string $guildId, array $currentRoleIds): void
    {
        $user->loadMissing(['rank', 'unit', 'position', 'specialty', 'status']);

        $desired = self::desiredRoles($user)
            ->map(fn (string $name, string $key): ?string => DiscordRoleSyncService::ensureRole($guildId, $key, $name))
            ->filter()
            ->values();

        $managed = collect((array) data_get(self::settings(), 'managed_roles', []))->values();
        $current = collect($currentRoleIds);

        $desired->diff($current)->each(fn (string $roleId): bool => DiscordService::addMemberRole($guildId, (string) $user->discord_user_id, $roleId));

        $current->intersect($managed)->diff($desired)->each(fn (string $roleId): bool => DiscordService::removeMemberRole($guildId, (string) $user->discord_user_id, $roleId));
    }

    /**
     * Get the role names the member should hold, keyed by what each stands for.
     *
     * @return Collection<string, string>
     */
    protected static function desiredRoles(User $user): Collection
    {
        return collect([
            'rank:'.$user->rank_id => $user->rank?->name,
            'unit:'.$user->unit_id => $user->unit?->name,
        ])
            ->when(
                self::syncs(DiscordRoleType::POSITION),
                fn (Collection $roles): Collection => $roles->put(
                    'position:'.$user->position_id,
                    $user->position?->name,
                ),
            )
            ->when(
                self::syncs(DiscordRoleType::SPECIALTY),
                fn (Collection $roles): Collection => $roles->put(
                    'specialty:'.$user->specialty_id,
                    $user->specialty?->name,
                ),
            )
            ->when(
                self::syncs(DiscordRoleType::STATUS),
                fn (Collection $roles): Collection => $roles->put('status:'.$user->status_id, $user->status?->name),
            )
            ->when(
                self::syncs(DiscordRoleType::QUALIFICATION),
                fn (Collection $roles): Collection => $roles->merge(self::qualificationRoles($user)),
            )
            ->filter(fn (?string $name): bool => filled($name));
    }

    /**
     * Get a role name for each current qualification.
     *
     * @return Collection<string, string>
     */
    protected static function qualificationRoles(User $user): Collection
    {
        return QualificationRecord::query()
            ->whereBelongsTo($user)
            ->with('qualification')
            ->current()
            ->get()
            ->mapWithKeys(fn (QualificationRecord $record): array => [
                'qualification:'.$record->qualification_id => $record->qualification?->name,
            ])
            ->toBase();
    }

    protected static function syncs(DiscordRoleType $type): bool
    {
        return in_array($type->value, (array) data_get(self::settings(), 'sync_role_types', []), true);
    }

    /**
     * Finds the role PERSCOM created for a rank or unit, recreating it if someone deleted it in
     * Discord. A lock stops two members being synced at once from creating duplicate roles.
     *
     * @throws ConnectionException
     */
    protected static function ensureRole(string $guildId, string $key, string $name): ?string
    {
        return Cache::lock(sprintf('discord-role:%s:%s', $guildId, $key), 30)->block(15, function () use ($guildId, $key, $name): ?string {
            $roleId = data_get(DiscordRoleSyncService::settings(fresh: true), 'managed_roles.'.$key);

            $exists = filled($roleId) && collect(DiscordService::getRoles($guildId))->contains(fn (array $role): bool => (string) data_get($role, 'id') === (string) $roleId);

            if ($exists) {
                return (string) $roleId;
            }

            $roleId = DiscordService::createRole($guildId, $name);

            if (filled($roleId)) {
                /** @var IntegrationSettings $settings */
                $settings = resolve(IntegrationSettings::class);
                $settings->refresh();
                $settings->discord_settings = [
                    ...($settings->discord_settings ?? []),
                    'managed_roles' => [...(array) data_get($settings->discord_settings, 'managed_roles', []), $key => $roleId],
                ];
                $settings->save();
            }

            return $roleId;
        });
    }

    /**
     * Get the Discord integration settings.
     *
     * @return array<string, mixed>
     */
    protected static function settings(bool $fresh = false): array
    {
        /** @var IntegrationSettings $settings */
        $settings = resolve(IntegrationSettings::class);

        if ($fresh) {
            $settings->refresh();
        }

        return $settings->discord_settings ?? [];
    }
}
