<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Passport\CreatePersonalAccessToken;
use App\Exceptions\ApiKeyException;
use App\Models\PassportClient;
use App\Models\PassportToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenResult;
use Laravel\Passport\Token;

use function in_array;
use function sprintf;

class ApiKeyService
{
    /**
     * The scope a connection needs to manage the user's API keys.
     */
    public const string MANAGE_SCOPE = 'manage:apikey';

    public const int DEFAULT_LIFETIME_DAYS = 90;

    public const int MAX_LIFETIME_DAYS = 365;

    /**
     * Scopes a key created from another token may never carry.
     *
     * A key minted this way cannot mint more keys or pose as an AI connection.
     *
     * @var array<int, string>
     */
    public const array RESERVED_SCOPES = [self::MANAGE_SCOPE, 'mcp:use'];

    /**
     * The activity log for key changes, kept apart from the API request logs.
     */
    public const string LOG_NAME = 'api_keys';

    /**
     * Query the user's active personal API keys.
     *
     * This is the same set the API Keys page lists.
     *
     * @return Builder<PassportToken>
     */
    public static function ownedBy(User $user): Builder
    {
        return PassportToken::query()
            ->where('user_id', $user->getKey())
            ->where('revoked', false)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()))
            ->whereHas('client', fn (Builder $query): Builder => $query
                ->where('name', PassportClient::SYSTEM_PERSONAL_ACCESS_CLIENT));
    }

    /**
     * List the user's active personal API keys, newest first.
     *
     * @return Collection<int, PassportToken>
     *
     * @throws ApiKeyException when the connection lacks the manage scope or the user may not view keys
     */
    public static function list(User $user, ?ScopeAuthorizable $connection): Collection
    {
        static::guardConnection($connection);
        static::guardPolicy($user->can('viewAny', PassportToken::class));

        return static::ownedBy($user)->latest()->get();
    }

    /**
     * Create a personal API key limited to the scopes the granting token holds.
     *
     * @param  array<int, string>  $scopes
     *
     * @throws ApiKeyException when the grantor lacks the manage scope or the scopes, or the user may not
     *                         create keys
     */
    public static function create(
        User $user,
        string $name,
        array $scopes,
        ?int $lifetimeDays,
        ScopeAuthorizable $grantor,
        string $via,
    ): PersonalAccessTokenResult {
        static::guardConnection($grantor);
        static::guardPolicy($user->can('create', PassportToken::class));

        $scopes = static::grantableScopes($scopes, $grantor);
        $lifetimeDays = static::lifetime($lifetimeDays);

        $result = DB::transaction(
            fn (): PersonalAccessTokenResult => static::issue($user, $name, $scopes, $lifetimeDays),
        );

        static::log($user, $result->getToken(), $via, sprintf('Created the API key "%s".', $name));

        return $result;
    }

    /**
     * Revoke one of the user's keys, which stops it working immediately.
     *
     * @throws ApiKeyException when the connection lacks the manage scope or is using the key, or the
     *                         user may not delete it
     */
    public static function revoke(User $user, PassportToken $token, ?ScopeAuthorizable $current, string $via): void
    {
        static::guardConnection($current);
        static::guardPolicy($user->can('delete', $token));
        static::guardCurrentConnection($token, $current);

        $token->revoke();

        static::log($user, $token, $via, sprintf('Revoked the API key "%s".', $token->name));
    }

    /**
     * Replace a key with one of the same owner, name, scopes and lifetime.
     *
     * The lifetime is capped like a new key's, and a connection must hold the key's scopes.
     *
     * @throws ApiKeyException when the connection lacks the manage scope, is using the key or lacks its
     *                         scopes, or the user may not create and delete keys
     */
    public static function rotate(
        User $user,
        PassportToken $token,
        ?ScopeAuthorizable $current,
        string $via,
    ): PersonalAccessTokenResult {
        static::guardConnection($current);
        static::guardPolicy($user->can('create', PassportToken::class) && $user->can('delete', $token));
        static::guardCurrentConnection($token, $current);

        $scopes = Arr::wrap($token->scopes);

        if ($current instanceof ScopeAuthorizable) {
            $scopes = static::grantableScopes($scopes, $current);
        }

        $lifetimeDays = static::lifetime(filled($token->expires_at) && filled($token->created_at)
            ? (int) $token->created_at->diffInDays($token->expires_at)
            : null);

        $owner = User::query()->find($token->user_id) ?? $user;

        $result = DB::transaction(function () use ($owner, $token, $scopes, $lifetimeDays): PersonalAccessTokenResult {
            $result = static::issue($owner, (string) $token->name, $scopes, $lifetimeDays);

            $token->revoke();

            return $result;
        });

        static::log(
            $user,
            $result->getToken(),
            $via,
            sprintf('Rotated the API key "%s".', $token->name),
            ['replaced_key_id' => $token->getKey()],
        );

        return $result;
    }

    /**
     * Check that a connection holds the scope that lets it manage API keys.
     *
     * A request without a connection token, such as a dashboard session, passes.
     *
     * @throws ApiKeyException when the connection lacks the manage scope
     */
    public static function guardConnection(?ScopeAuthorizable $connection): void
    {
        if ($connection instanceof ScopeAuthorizable && $connection->cant(static::MANAGE_SCOPE)) {
            throw ApiKeyException::missingManageScope(static::MANAGE_SCOPE);
        }
    }

    /**
     * Limit requested scopes to known, unreserved ones the grantor holds.
     *
     * @param  array<int, string>  $scopes
     * @return array<int, string>
     *
     * @throws ApiKeyException when a scope is reserved, unknown, or not held by the grantor
     */
    public static function grantableScopes(array $scopes, ScopeAuthorizable $grantor): array
    {
        $scopes = collect($scopes)->filter()->unique()->values();
        $held = static::scopesOf($grantor);

        $reserved = $scopes->intersect(static::RESERVED_SCOPES)->values();
        if ($reserved->isNotEmpty()) {
            throw ApiKeyException::reservedScopes($reserved->all());
        }

        if ($scopes->contains('*')) {
            if (! in_array('*', $held, true)) {
                throw ApiKeyException::scopesNotGrantable(['*']);
            }

            return ['*'];
        }

        $unknown = $scopes->reject(fn (string $scope): bool => Passport::hasScope($scope))->values();
        if ($unknown->isNotEmpty()) {
            throw ApiKeyException::unknownScopes($unknown->all());
        }

        $missing = $scopes
            ->reject(fn (string $scope): bool => in_array('*', $held, true) || in_array($scope, $held, true))
            ->values();
        if ($missing->isNotEmpty()) {
            throw ApiKeyException::scopesNotGrantable($missing->all());
        }

        return $scopes->all();
    }

    /**
     * Get the scopes a request's access token or a stored token carries.
     *
     * @return array<int, string>
     */
    public static function scopesOf(ScopeAuthorizable $token): array
    {
        return match (true) {
            $token instanceof AccessToken => Arr::wrap($token->oauth_scopes),
            $token instanceof Token => Arr::wrap($token->getAttribute('scopes')),
            default => [],
        };
    }

    /**
     * Get the id of the stored token behind a request's or a stored token.
     */
    public static function idOf(?ScopeAuthorizable $token): ?string
    {
        return match (true) {
            $token instanceof AccessToken => $token->oauth_access_token_id,
            $token instanceof Token => (string) $token->getKey(),
            default => null,
        };
    }

    /**
     * Clamp a lifetime in days to the allowed range, defaulting when null.
     */
    protected static function lifetime(?int $days): int
    {
        return min(max($days ?? static::DEFAULT_LIFETIME_DAYS, 1), static::MAX_LIFETIME_DAYS);
    }

    /**
     * Issue a personal access token whose JWT expires along with the key.
     *
     * @param  array<int, string>  $scopes
     */
    protected static function issue(
        User $user,
        string $name,
        array $scopes,
        int $lifetimeDays,
    ): PersonalAccessTokenResult {
        $previous = Passport::personalAccessTokensExpireIn();

        Passport::personalAccessTokensExpireIn(now()->addDays($lifetimeDays));

        try {
            return CreatePersonalAccessToken::handle($user, $name, $scopes);
        } finally {
            Passport::personalAccessTokensExpireIn($previous);
        }
    }

    /**
     * Refuse an action the user's API key permissions do not allow.
     *
     * @throws ApiKeyException when the action is not allowed
     */
    protected static function guardPolicy(bool $allowed): void
    {
        if (! $allowed) {
            throw ApiKeyException::notAllowed();
        }
    }

    /**
     * Refuse to change the key the current connection is using.
     *
     * @throws ApiKeyException when the connection is using the key
     */
    protected static function guardCurrentConnection(PassportToken $token, ?ScopeAuthorizable $current): void
    {
        if (filled($current) && static::idOf($current) === (string) $token->getKey()) {
            throw ApiKeyException::currentConnection();
        }
    }

    /**
     * Record a key change in the API key activity log.
     *
     * @param  array<string, mixed>  $properties
     */
    protected static function log(
        User $user,
        Token $token,
        string $via,
        string $description,
        array $properties = [],
    ): void {
        activity(static::LOG_NAME)
            ->causedBy($user)
            ->withProperties([
                'via' => $via,
                'key_id' => $token->getKey(),
                'name' => $token->getAttribute('name'),
                'scopes' => $token->getAttribute('scopes'),
                ...$properties,
            ])
            ->log($description);
    }
}
