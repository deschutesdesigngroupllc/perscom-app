<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Mcp\Tools;

use App\Actions\Passport\CreatePersonalAccessToken;
use App\Models\Activity;
use App\Models\PassportToken;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Tenant\Mcp\McpTestCase;

use function sprintf;

class ApiKeyToolsTest extends McpTestCase
{
    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = User::factory()->unassigned()->createQuietly();
        $this->member->givePermissionTo(['view_any_passport_token', 'create_passport_token', 'delete_passport_token']);
    }

    public function test_key_tools_require_the_manage_scope(): void
    {
        $token = $this->apiKey(['view:user'], $this->member);
        [, $key] = $this->issueKey(['view:user'], $this->member);

        collect([
            ['list_api_keys', []],
            ['create_api_key', ['name' => 'Widget', 'scopes' => ['view:user']]],
            ['revoke_api_key', ['id' => $key->getKey()]],
            ['rotate_api_key', ['id' => $key->getKey()]],
            ['revoke_api_key', ['id' => 'unknown']],
        ])->each(function (array $call) use ($token): void {
            $error = $this->toolError($this->callTool($call[0], $call[1], $token));

            $this->assertStringContainsString(ApiKeyService::MANAGE_SCOPE, $error, $call[0]);
        });

        $this->assertFalse($key->refresh()->revoked);
        $this->assertSame(2, PassportToken::query()->count());
    }

    public function test_key_tools_require_the_member_to_be_allowed_to_manage_keys(): void
    {
        $member = User::factory()->unassigned()->createQuietly();

        $error = $this->toolError($this->callTool('create_api_key', [
            'name' => 'Widget',
            'scopes' => ['view:user'],
        ], $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $member)));

        $this->assertStringContainsString('not allowed', $error);
        $this->assertSame(1, PassportToken::query()->count());
    }

    public function test_revoke_and_rotate_require_permission_to_delete_keys(): void
    {
        $member = User::factory()->unassigned()->createQuietly();
        $member->givePermissionTo(['view_any_passport_token', 'create_passport_token']);

        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $member);
        [, $key] = $this->issueKey(['view:user'], $member);

        collect(['revoke_api_key', 'rotate_api_key'])->each(function (string $tool) use ($connection, $key): void {
            $error = $this->toolError($this->callTool($tool, ['id' => $key->getKey()], $connection));

            $this->assertStringContainsString('not allowed', $error, $tool);
        });

        $this->assertFalse($key->refresh()->revoked);
        $this->assertSame(2, PassportToken::query()->count());
    }

    public function test_create_returns_a_working_key_that_expires_in_ninety_days(): void
    {
        $result = $this->toolJson($this->callTool('create_api_key', [
            'name' => 'Roster widget',
            'scopes' => ['view:user'],
        ], $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $this->member)));

        $this->assertSame('Roster widget', $result['name']);
        $this->assertSame(['view:user'], $result['scopes']);
        $this->assertNotEmpty($result['key']);
        $this->assertStringContainsString('only time', $result['notice']);
        $this->assertSame((string) $this->tenant->getTenantKey(), $result['connection']['headers']['X-Perscom-Id']);

        /** @var PassportToken $key */
        $key = PassportToken::query()->findOrFail($result['id']);
        $this->assertTrue($key->expires_at->between(now()->addDays(89), now()->addDays(91)));
        $this->assertSame($this->member->getKey(), $key->user_id);

        $this->assertApiAccepts($result['key']);

        $this->assertTrue(Activity::query()
            ->where('log_name', ApiKeyService::LOG_NAME)
            ->where('causer_id', $this->member->getKey())
            ->where('properties->via', 'mcp')
            ->where('properties->key_id', $result['id'])
            ->exists());
    }

    public function test_create_honors_a_shorter_lifetime_and_rejects_a_longer_one(): void
    {
        $token = $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $this->member);

        $result = $this->toolJson($this->callTool('create_api_key', [
            'name' => 'Short lived',
            'scopes' => ['view:user'],
            'expires_in_days' => 7,
        ], $token));

        $expiresAt = PassportToken::query()->findOrFail($result['id'])->expires_at;

        $this->assertTrue($expiresAt->between(now()->addDays(6), now()->addDays(8)));

        $error = $this->toolError($this->callTool('create_api_key', [
            'name' => 'Too long',
            'scopes' => ['view:user'],
            'expires_in_days' => 400,
        ], $token));

        $this->assertStringContainsString('365 days', $error);
    }

    public function test_create_refuses_scopes_the_connection_does_not_have(): void
    {
        $error = $this->toolError($this->callTool('create_api_key', [
            'name' => 'Escalation',
            'scopes' => ['view:user', 'delete:user'],
        ], $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $this->member)));

        $this->assertStringContainsString('delete:user', $error);
        $this->assertStringNotContainsString('view:user', $error);
        $this->assertSame(1, PassportToken::query()->count());
    }

    public function test_create_refuses_reserved_and_wildcard_scopes(): void
    {
        $token = $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'mcp:use', 'view:user'], $this->member);

        collect([[ApiKeyService::MANAGE_SCOPE], ['mcp:use'], ['*']])->each(function (array $scopes) use ($token): void {
            $this->toolError($this->callTool('create_api_key', ['name' => 'Nope', 'scopes' => $scopes], $token));
        });

        $this->assertSame(1, PassportToken::query()->count());
    }

    public function test_a_wildcard_connection_may_create_a_wildcard_key(): void
    {
        $result = $this->toolJson($this->callTool('create_api_key', [
            'name' => 'Full access',
            'scopes' => ['*'],
        ], $this->apiKey(['*'], $this->member)));

        $this->assertSame(['*'], $result['scopes']);
    }

    public function test_create_refuses_unknown_scopes(): void
    {
        $error = $this->toolError($this->callTool('create_api_key', [
            'name' => 'Typo',
            'scopes' => ['view:usr'],
        ], $this->apiKey(['*'], $this->member)));

        $this->assertStringContainsString('view:usr', $error);
    }

    public function test_list_shows_only_the_members_active_keys_without_secrets(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE], $this->member);
        [, $revoked] = $this->issueKey(['view:user'], $this->member);
        $this->apiKey(['view:user']);
        $this->apiKey(['view:rank'], $this->member);
        $oauth = $this->oauthClientToken($this->member);
        $revoked->revoke();

        $keys = collect($this->toolJson($this->callTool('list_api_keys', [], $connection))['keys']);

        $this->assertCount(2, $keys);
        $this->assertEqualsCanonicalizing(
            [[ApiKeyService::MANAGE_SCOPE], ['view:rank']],
            $keys->pluck('scopes')->all(),
        );
        $this->assertNotContains($oauth->getKey(), $keys->pluck('id')->all());
        $this->assertCount(1, $keys->where('current_connection', true));
        $keys->each(fn (array $key): null => $this->assertArrayNotHasKey('key', $key));
    }

    public function test_revoke_stops_a_key_from_working(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE], $this->member);
        [$plain, $key] = $this->issueKey(['view:user'], $this->member);

        $result = $this->toolJson($this->callTool('revoke_api_key', ['id' => $key->getKey()], $connection));

        $this->assertTrue($result['revoked']);
        $this->assertTrue($key->refresh()->revoked);
        $this->assertApiRejects($plain);
        $this->assertTrue(Activity::query()
            ->where('log_name', ApiKeyService::LOG_NAME)
            ->where('properties->key_id', $key->getKey())
            ->exists());
    }

    public function test_revoke_cannot_touch_another_members_key(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE], $this->member);
        [, $other] = $this->issueKey(['view:user'], User::factory()->unassigned()->createQuietly());

        $error = $this->toolError($this->callTool('revoke_api_key', ['id' => $other->getKey()], $connection));

        $this->assertStringContainsString('no active API key', $error);
        $this->assertFalse($other->refresh()->revoked);
    }

    public function test_revoke_cannot_touch_the_members_oauth_client_tokens(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE], $this->member);
        $oauth = $this->oauthClientToken($this->member);

        collect(['revoke_api_key', 'rotate_api_key'])->each(function (string $tool) use ($connection, $oauth): void {
            $error = $this->toolError($this->callTool($tool, ['id' => $oauth->getKey()], $connection));

            $this->assertStringContainsString('no active API key', $error, $tool);
        });

        $this->assertFalse($oauth->refresh()->revoked);
    }

    public function test_the_current_connection_cannot_revoke_or_rotate_itself(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE], $this->member);
        $self = PassportToken::query()->firstOrFail();

        collect(['revoke_api_key', 'rotate_api_key'])->each(function (string $tool) use ($connection, $self): void {
            $error = $this->toolError($this->callTool($tool, ['id' => $self->getKey()], $connection));

            $this->assertStringContainsString('this connection is using', $error);
        });

        $this->assertFalse($self->refresh()->revoked);
        $this->assertSame(1, PassportToken::query()->count());
    }

    public function test_rotate_replaces_the_key_and_revokes_the_old_one(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $this->member);
        [$plain, $old] = $this->issueKey(['view:user'], $this->member);
        $old->forceFill([
            'name' => 'Discord bot',
            'created_at' => now()->subDays(10),
            'expires_at' => now()->addDays(20),
        ])->save();

        $result = $this->toolJson($this->callTool('rotate_api_key', ['id' => $old->getKey()], $connection));

        $this->assertSame('Discord bot', $result['name']);
        $this->assertSame(['view:user'], $result['scopes']);
        $this->assertSame($old->getKey(), $result['replaced_key_id']);
        $this->assertTrue($old->refresh()->revoked);

        /** @var PassportToken $replacement */
        $replacement = PassportToken::query()->findOrFail($result['id']);
        $this->assertTrue(
            $replacement->expires_at->between(now()->addDays(29), now()->addDays(31)),
            'The replacement keeps the original 30 day lifetime.',
        );

        $this->assertApiRejects($plain);
        $this->assertApiAccepts($result['key']);
    }

    public function test_rotate_refuses_a_key_with_scopes_the_connection_does_not_have(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $this->member);
        [, $full] = $this->issueKey(['*'], $this->member);

        $error = $this->toolError($this->callTool('rotate_api_key', ['id' => $full->getKey()], $connection));

        $this->assertStringContainsString('*', $error);
        $this->assertFalse($full->refresh()->revoked);
        $this->assertSame(2, PassportToken::query()->count());
    }

    public function test_key_changes_are_rate_limited(): void
    {
        $connection = $this->apiKey([ApiKeyService::MANAGE_SCOPE, 'view:user'], $this->member);
        $arguments = ['name' => 'One more', 'scopes' => ['view:user']];

        collect(range(1, 10))->each(fn (): int => RateLimiter::hit(
            sprintf('mcp-api-keys:%s:%s', 'another-organization', $this->member->getKey()),
        ));

        $this->toolJson($this->callTool('create_api_key', $arguments, $connection));

        collect(range(1, 10))->each(fn (): int => RateLimiter::hit(
            sprintf('mcp-api-keys:%s:%s', $this->tenant->getTenantKey(), $this->member->getKey()),
        ));

        $error = $this->toolError($this->callTool('create_api_key', $arguments, $connection));

        $this->assertStringContainsString('Too many', $error);
    }

    /**
     * @param  array<int, string>  $scopes
     * @return array{0: string, 1: PassportToken}
     */
    protected function issueKey(array $scopes, User $user): array
    {
        $result = CreatePersonalAccessToken::handle($user, 'Integration', $scopes);

        /** @var PassportToken $token */
        $token = $result->getToken();

        return [$result->accessToken, $token];
    }

    protected function oauthClientToken(User $user): PassportToken
    {
        return PassportToken::factory()->createQuietly([
            'user_id' => $user->getKey(),
            'scopes' => ['view:user'],
            'expires_at' => now()->addDay(),
        ]);
    }

    protected function assertApiAccepts(string $key): void
    {
        $this->callApiMe($key)->assertOk();
    }

    protected function assertApiRejects(string $key): void
    {
        $this->callApiMe($key)->assertUnauthorized();
    }

    protected function callApiMe(string $key): TestResponse
    {
        Auth::forgetGuards();
        URL::forceRootUrl(config('api.url').'/'.config('api.version'));

        $response = $this->withToken($key)->getJson('/me');

        URL::forceRootUrl(null);
        Auth::forgetGuards();

        return $response;
    }
}
