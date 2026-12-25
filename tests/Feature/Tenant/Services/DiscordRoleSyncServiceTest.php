<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Jobs\Tenant\RemoveDiscordRoles;
use App\Jobs\Tenant\SyncDiscordMember;
use App\Models\Position;
use App\Models\Qualification;
use App\Models\QualificationRecord;
use App\Models\Rank;
use App\Models\Specialty;
use App\Models\Status;
use App\Models\Unit;
use App\Models\User;
use App\Services\DiscordRoleSyncService;
use App\Settings\IntegrationSettings;
use Generator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class DiscordRoleSyncServiceTest extends TenantTestCase
{
    public static function roleTypes(): Generator
    {
        yield 'position on' => ['position', Position::class, true];
        yield 'position off' => ['position', Position::class, false];
        yield 'specialty on' => ['specialty', Specialty::class, true];
        yield 'specialty off' => ['specialty', Specialty::class, false];
        yield 'status on' => ['status', Status::class, true];
        yield 'status off' => ['status', Status::class, false];
    }

    /**
     * @param  class-string<Position|Specialty|Status>  $model
     */
    #[DataProvider('roleTypes')]
    public function test_an_additional_role_is_given_only_when_its_type_is_on(
        string $type,
        string $model,
        bool $isOn,
    ): void {
        $this->configure(['sync_roles' => true, 'sync_role_types' => $isOn ? [$type] : []]);
        $record = $model::factory()->createQuietly(['name' => 'Team Leader']);
        $user = User::factory()->createQuietly([
            'rank_id' => null,
            'unit_id' => null,
            'position_id' => null,
            'specialty_id' => null,
            'status_id' => null,
            $type.'_id' => $record->getKey(),
            'discord_user_id' => 'discord-jane',
        ]);

        Http::fake([
            'discord.com/api/guilds/guild-1/members/discord-jane/roles/*' => Http::response(status: 204),
            'discord.com/api/guilds/guild-1/members/discord-jane' => Http::response(['roles' => []]),
            'discord.com/api/guilds/guild-1/roles' => Http::response(['id' => 'new-role']),
        ]);

        DiscordRoleSyncService::sync($user);

        $this->assertCount($isOn ? 1 : 0, Http::recorded(
            fn (Request $request): bool => $request->method() === 'POST' && $request['name'] === 'Team Leader',
        ));
        $this->assertCount($isOn ? 1 : 0, Http::recorded(
            fn (Request $request): bool => $request->method() === 'PUT'
                && Str::endsWith($request->url(), 'roles/new-role'),
        ));
    }

    public function test_sync_swaps_managed_roles_and_sets_the_nickname(): void
    {
        $rank = Rank::factory()->createQuietly(['name' => 'Sergeant', 'abbreviation' => 'SGT']);
        $unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);

        $this->configure(['sync_roles' => true, 'sync_nicknames' => true, 'managed_roles' => [
            'rank:999' => 'old-rank-role',
            'unit:'.$unit->getKey() => 'unit-role',
        ]]);

        $user = User::factory()->createQuietly([
            'name' => 'Jane Doe',
            'rank_id' => $rank->getKey(),
            'unit_id' => $unit->getKey(),
            'discord_user_id' => 'discord-jane',
        ]);

        Http::fake([
            'discord.com/api/guilds/guild-1/members/discord-jane/roles/*' => Http::response(status: 204),
            'discord.com/api/guilds/guild-1/members/discord-jane' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['roles' => ['old-rank-role', 'unit-role', 'server-booster']])
                : Http::response(['nick' => 'SGT Jane Doe']),
            'discord.com/api/guilds/guild-1/roles' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response([['id' => 'unit-role', 'name' => 'Alpha Company']])
                : Http::response(['id' => 'sergeant-role', 'name' => 'Sergeant']),
        ]);

        DiscordRoleSyncService::sync($user);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && Str::endsWith($request->url(), 'guilds/guild-1/roles')
            && $request['name'] === 'Sergeant');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && Str::endsWith($request->url(), 'roles/sergeant-role'));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && Str::endsWith($request->url(), 'roles/old-rank-role'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && Str::endsWith($request->url(), 'roles/server-booster'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && $request['name'] === 'Alpha Company');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request['nick'] === 'SGT Jane Doe');

        $this->assertSame('sergeant-role', data_get(resolve(IntegrationSettings::class)->discord_settings, 'managed_roles.rank:'.$rank->getKey()));
    }

    public function test_only_current_qualifications_become_roles(): void
    {
        $this->configure(['sync_roles' => true, 'sync_role_types' => ['qualification']]);
        $user = User::factory()->createQuietly(
            ['rank_id' => null, 'unit_id' => null, 'discord_user_id' => 'discord-jane'],
        );
        $medic = Qualification::factory()->createQuietly(['name' => 'Medic']);
        $diver = Qualification::factory()->createQuietly(['name' => 'Diver']);
        QualificationRecord::factory()->createQuietly(
            ['user_id' => $user->getKey(), 'qualification_id' => $medic->getKey(), 'expires_at' => null],
        );
        QualificationRecord::factory()->createQuietly(
            ['user_id' => $user->getKey(), 'qualification_id' => $diver->getKey(), 'expires_at' => now()->subDay()],
        );

        Http::fake([
            'discord.com/api/guilds/guild-1/members/discord-jane/roles/*' => Http::response(status: 204),
            'discord.com/api/guilds/guild-1/members/discord-jane' => Http::response(['roles' => []]),
            'discord.com/api/guilds/guild-1/roles' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response([])
                : Http::response(['id' => 'medic-role', 'name' => 'Medic']),
        ]);

        DiscordRoleSyncService::sync($user);

        Http::assertSent(
            fn (Request $request): bool => $request->method() === 'PUT' && Str::endsWith(
                $request->url(),
                'roles/medic-role',
            ),
        );
        Http::assertNotSent(
            fn (Request $request): bool => $request->method() === 'POST' && $request['name'] === 'Diver',
        );
    }

    public function test_turning_sync_off_stops_it(): void
    {
        $this->configure(['sync_roles' => false, 'sync_nicknames' => false]);

        $this->assertFalse(DiscordRoleSyncService::isEnabled());
    }

    public function test_members_who_are_not_in_the_server_are_skipped(): void
    {
        $this->configure(['sync_roles' => true]);

        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-gone']);

        Http::fake(['discord.com/api/guilds/guild-1/members/discord-gone' => Http::response(['message' => 'Unknown Member'], 404)]);

        DiscordRoleSyncService::sync($user);

        Http::assertSentCount(1);
    }

    public function test_promotions_queue_a_sync_when_it_is_enabled(): void
    {
        Queue::fake();

        $this->configure(['sync_roles' => true]);

        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);
        $user->update(['rank_id' => Rank::factory()->createQuietly()->getKey()]);

        Queue::assertPushed(SyncDiscordMember::class, fn (SyncDiscordMember $job): bool => $job->userId === $user->getKey());
    }

    public function test_unlinking_discord_takes_back_only_the_managed_roles(): void
    {
        $this->configure(['sync_roles' => true, 'managed_roles' => ['rank:1' => 'rank-role']]);

        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);

        Http::fake([
            'discord.com/api/guilds/guild-1/members/discord-jane' => Http::response([
                'roles' => ['rank-role', 'server-booster'],
            ]),
            'discord.com/api/guilds/guild-1/members/discord-jane/roles/*' => Http::response(status: 204),
        ]);

        $user->disconnectDiscordAccount();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && Str::endsWith($request->url(), 'roles/rank-role'));
        Http::assertNotSent(fn (Request $request): bool => Str::endsWith($request->url(), 'roles/server-booster'));
    }

    public function test_unlinking_takes_roles_back_after_sync_is_turned_off(): void
    {
        $this->configure(['sync_roles' => false, 'managed_roles' => ['rank:1' => 'rank-role']]);
        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);
        Queue::fake();

        $user->update(['discord_user_id' => null]);

        Queue::assertPushed(
            RemoveDiscordRoles::class,
            fn (RemoveDiscordRoles $job): bool => $job->discordUserId === 'discord-jane',
        );
    }

    public function test_deleting_a_linked_member_queues_their_roles_for_removal(): void
    {
        $this->configure(['sync_roles' => true, 'managed_roles' => ['rank:1' => 'rank-role']]);
        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);
        Queue::fake();

        $user->delete();

        Queue::assertPushed(
            RemoveDiscordRoles::class,
            fn (RemoveDiscordRoles $job): bool => $job->discordUserId === 'discord-jane',
        );
    }

    public function test_a_new_qualification_queues_a_sync(): void
    {
        $this->configure(['sync_roles' => true]);
        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);
        Queue::fake();

        QualificationRecord::factory()->for($user)->create();

        Queue::assertPushed(
            SyncDiscordMember::class,
            fn (SyncDiscordMember $job): bool => $job->userId === $user->getKey(),
        );
    }

    public function test_a_deleted_qualification_queues_a_sync(): void
    {
        $this->configure(['sync_roles' => true]);
        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);
        $record = QualificationRecord::factory()->for($user)->createQuietly();
        Queue::fake();

        $record->delete();

        Queue::assertPushed(
            SyncDiscordMember::class,
            fn (SyncDiscordMember $job): bool => $job->userId === $user->getKey(),
        );
    }

    public function test_nothing_is_queued_when_sync_is_off(): void
    {
        Queue::fake();

        $this->configure([]);

        $user = User::factory()->createQuietly(['discord_user_id' => 'discord-jane']);
        $user->update(['rank_id' => Rank::factory()->createQuietly()->getKey()]);

        Queue::assertNotPushed(SyncDiscordMember::class);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function configure(array $settings): void
    {
        $integration = resolve(IntegrationSettings::class);
        $integration->discord_settings = ['discord_enabled' => true, 'discord_server' => 'guild-1', ...$settings];
        $integration->save();
    }
}
