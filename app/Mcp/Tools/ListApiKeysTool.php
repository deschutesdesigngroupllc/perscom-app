<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\ApiKeyException;
use App\Mcp\Tools\Concerns\ManagesApiKeys;
use App\Models\PassportToken;
use App\Services\ApiKeyService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_api_keys')]
#[Title('List API Keys')]
#[Description(
    "List the signed-in member's active PERSCOM API keys with their scopes and expiry. Key secrets are never "
    .'returned. Requires the manage:apikey scope.',
)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListApiKeysTool extends Tool
{
    use ManagesApiKeys;

    public function handle(Request $request): Response
    {
        if (($denied = $this->denyConnection($request)) instanceof Response) {
            return $denied;
        }

        $user = $this->member($request);
        $connection = $this->connectionToken($request);
        $current = ApiKeyService::idOf($connection);

        try {
            $keys = ApiKeyService::list($user, $connection);
        } catch (ApiKeyException $apiKeyException) {
            return Response::error($apiKeyException->getMessage());
        }

        return Response::json([
            'keys' => $keys
                ->map(fn (PassportToken $key): array => [
                    ...$this->describeKey($key),
                    'current_connection' => (string) $key->getKey() === $current,
                ])
                ->all(),
        ]);
    }
}
