<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Actions\Passport\CreatePersonalAccessToken;
use App\Exceptions\ApiKeyException;
use App\Models\Activity;
use App\Models\PassportToken;
use App\Models\User;
use App\Services\ApiKeyService;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Tests\Feature\Tenant\TenantTestCase;

class ApiKeyServiceTest extends TenantTestCase
{
    public function test_grantable_scopes_must_be_held_by_the_grantor(): void
    {
        $grantor = new AccessToken(['oauth_scopes' => ['view:user', 'view:rank', ApiKeyService::MANAGE_SCOPE]]);

        $this->assertSame(['view:user'], ApiKeyService::grantableScopes(['view:user', 'view:user'], $grantor));

        $this->expectException(ApiKeyException::class);
        $this->expectExceptionMessage('update:user');

        ApiKeyService::grantableScopes(['view:user', 'update:user'], $grantor);
    }

    public function test_a_wildcard_grantor_may_grant_any_known_scope_but_not_reserved_ones(): void
    {
        $grantor = new AccessToken(['oauth_scopes' => ['*']]);

        $this->assertSame(['delete:user'], ApiKeyService::grantableScopes(['delete:user'], $grantor));
        $this->assertSame(['*'], ApiKeyService::grantableScopes(['*'], $grantor));

        $this->expectException(ApiKeyException::class);

        ApiKeyService::grantableScopes([ApiKeyService::MANAGE_SCOPE], $grantor);
    }

    public function test_rotating_another_members_key_keeps_the_owner_and_records_who_rotated_it(): void
    {
        $owner = User::factory()->unassigned()->createQuietly();
        $admin = $this->keyManager();

        /** @var PassportToken $original */
        $original = CreatePersonalAccessToken::handle($owner, 'Website', ['view:user'])->getToken();

        /** @var PassportToken $replacement */
        $replacement = ApiKeyService::rotate($admin, $original, null, via: 'dashboard')->getToken();

        $this->assertSame($owner->getKey(), $replacement->user_id);
        $this->assertSame('Website', $replacement->name);
        $this->assertTrue($original->refresh()->revoked);
        $activity = Activity::query()
            ->where('log_name', ApiKeyService::LOG_NAME)
            ->where('causer_id', $admin->getKey())
            ->sole();

        $this->assertSame('Rotated the API key "Website".', $activity->description);
        $this->assertSame($original->getKey(), $activity->getExtraProperty('replaced_key_id'));
    }

    public function test_rotation_caps_a_long_lifetime(): void
    {
        $owner = $this->keyManager();

        /** @var PassportToken $original */
        $original = CreatePersonalAccessToken::handle($owner, 'Legacy', ['view:user'])->getToken();
        $original->forceFill(['created_at' => now()->subYear(), 'expires_at' => now()->addYears(4)])->save();

        /** @var PassportToken $replacement */
        $replacement = ApiKeyService::rotate($owner, $original, null, via: 'dashboard')->getToken();

        $this->assertTrue($replacement->refresh()->expires_at->between(now()->addDays(364), now()->addDays(366)));
    }

    public function test_a_created_keys_token_expires_with_the_key(): void
    {
        $user = $this->keyManager();
        $grantor = new AccessToken(['oauth_scopes' => [ApiKeyService::MANAGE_SCOPE, 'view:user']]);
        $defaultLifetime = Passport::personalAccessTokensExpireIn();

        $result = ApiKeyService::create($user, 'Widget', ['view:user'], null, $grantor, via: 'mcp');

        $expiresAt = $this->tokenExpiry($result->accessToken);

        /** @var PassportToken $key */
        $key = $result->getToken();

        $this->assertTrue($expiresAt->between(now()->addDays(89), now()->addDays(91)));
        $this->assertTrue($key->refresh()->expires_at->diffInMinutes($expiresAt, true) < 1);
        $this->assertEquals($defaultLifetime, Passport::personalAccessTokensExpireIn());
    }

    public function test_a_rotated_keys_token_expires_with_the_key(): void
    {
        $owner = $this->keyManager();

        /** @var PassportToken $original */
        $original = CreatePersonalAccessToken::handle($owner, 'Website', ['view:user'])->getToken();
        $original->forceFill(['created_at' => now()->subDays(5), 'expires_at' => now()->addDays(25)])->save();

        $result = ApiKeyService::rotate($owner, $original, null, via: 'dashboard');

        $this->assertTrue($this->tokenExpiry($result->accessToken)->between(now()->addDays(29), now()->addDays(31)));
    }

    public function test_a_connection_without_the_manage_scope_cannot_create_keys(): void
    {
        $grantor = new AccessToken(['oauth_scopes' => ['view:user']]);

        $this->expectException(ApiKeyException::class);
        $this->expectExceptionMessage(ApiKeyService::MANAGE_SCOPE);

        ApiKeyService::create($this->keyManager(), 'Widget', ['view:user'], null, $grantor, via: 'mcp');
    }

    protected function keyManager(): User
    {
        $user = User::factory()->unassigned()->createQuietly();
        $user->givePermissionTo(['view_any_passport_token', 'create_passport_token', 'delete_passport_token']);

        return $user;
    }

    protected function tokenExpiry(string $jwt): CarbonInterface
    {
        $payload = json_decode(
            (string) base64_decode(strtr(Str::of($jwt)->explode('.')->get(1), '-_', '+/'), true),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return now()->setTimestamp((int) $payload['exp']);
    }
}
