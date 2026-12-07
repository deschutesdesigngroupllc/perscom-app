<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Exceptions\ApiKeyException;
use App\Models\PassportToken;
use App\Models\User;
use App\Services\ApiDocsService;
use App\Services\ApiKeyService;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\PersonalAccessTokenResult;

use function sprintf;

trait ManagesApiKeys
{
    /**
     * How many key changes a member may make per minute through MCP.
     */
    protected int $keyChangesPerMinute = 10;

    /**
     * Check that the connection is a member's token that may manage API keys.
     *
     * Returns the error to send back, or null when the connection may go ahead.
     */
    protected function denyConnection(Request $request): ?Response
    {
        $token = $this->connectionToken($request);

        if (! $request->user() instanceof User || ! $token instanceof ScopeAuthorizable) {
            return Response::error(
                'API keys can only be managed from a connection that signs in through PERSCOM OAuth '
                .'or with an API key.',
            );
        }

        try {
            ApiKeyService::guardConnection($token);
        } catch (ApiKeyException $apiKeyException) {
            return Response::error($apiKeyException->getMessage());
        }

        return null;
    }

    /**
     * Count a key change against the member's per-minute limit.
     *
     * Returns the error to send back, or null when the change may go ahead.
     */
    protected function denyTooManyChanges(Request $request): ?Response
    {
        $key = sprintf('mcp-api-keys:%s:%s', tenant()?->getTenantKey(), $this->member($request)->getKey());

        if (! RateLimiter::attempt($key, $this->keyChangesPerMinute, fn (): bool => true)) {
            return Response::error('Too many API key changes were made. Wait a minute before trying again.');
        }

        return null;
    }

    /**
     * Find the member's own active key, or the error to send back.
     */
    protected function ownedKeyOrError(Request $request, string $id): PassportToken|Response
    {
        return ApiKeyService::ownedBy($this->member($request))->find($id)
            ?? Response::error('You have no active API key with that id. Call list_api_keys to see your keys.');
    }

    /**
     * Get the signed-in member, once denyConnection() has passed.
     */
    protected function member(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * Get the token the connection signed in with.
     */
    protected function connectionToken(Request $request): ?ScopeAuthorizable
    {
        $user = $request->user();

        return $user instanceof User ? $user->token() : null;
    }

    /**
     * Describe a key, with its secret only when it was just created.
     *
     * @return array<string, mixed>
     */
    protected function describeKey(PassportToken $key, ?PersonalAccessTokenResult $created = null): array
    {
        return collect([
            'id' => $key->getKey(),
            'name' => $key->name,
            'scopes' => $key->scopes,
            'created_at' => $key->created_at?->toIso8601String(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'key' => $created?->accessToken,
            'connection' => filled($created) ? ApiDocsService::connection() : null,
            'notice' => filled($created)
                ? 'This is the only time the key is shown. Give it to the user or store it in a secret manager; '
                    .'do not repeat it in the conversation.'
                : null,
        ])->filter(filled(...))->all();
    }
}
