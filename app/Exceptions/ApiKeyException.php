<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Illuminate\Support\Arr;

use function sprintf;

class ApiKeyException extends Exception
{
    /**
     * Refuse scopes that do not exist.
     *
     * @param  array<int, string>  $scopes
     */
    public static function unknownScopes(array $scopes): self
    {
        return new self(sprintf(
            'These scopes do not exist: %s. Use the scopes listed by get_api_endpoint or search_api.',
            Arr::join($scopes, ', '),
        ));
    }

    /**
     * Refuse scopes the current connection does not hold.
     *
     * @param  array<int, string>  $scopes
     */
    public static function scopesNotGrantable(array $scopes): self
    {
        return new self(sprintf(
            'A new API key cannot have scopes your current connection does not have: %s. '
            .'Reconnect with those scopes first, or request fewer scopes.',
            Arr::join($scopes, ', '),
        ));
    }

    /**
     * Refuse scopes that are reserved for connections.
     *
     * @param  array<int, string>  $scopes
     */
    public static function reservedScopes(array $scopes): self
    {
        return new self(sprintf(
            'These scopes cannot be given to an API key created this way: %s.',
            Arr::join($scopes, ', '),
        ));
    }

    public static function currentConnection(): self
    {
        return new self(
            'That API key is the one this connection is using. '
            .'Revoke or rotate it from the API Keys page in PERSCOM instead.',
        );
    }

    public static function missingManageScope(string $scope): self
    {
        return new self(sprintf(
            'This connection cannot manage API keys. Reconnect the PERSCOM integration and approve the "%s" scope.',
            $scope,
        ));
    }

    public static function notAllowed(): self
    {
        return new self(
            'Your PERSCOM account is not allowed to do this with API keys. '
            .'Ask an administrator for API key permissions.',
        );
    }
}
