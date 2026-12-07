<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\ApiKeyException;
use App\Mcp\Tools\Concerns\ManagesApiKeys;
use App\Services\ApiKeyService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('revoke_api_key')]
#[Title('Revoke API Key')]
#[Description(
    "Revoke one of the signed-in member's PERSCOM API keys by id (from list_api_keys). Anything using the key "
    .'stops working immediately. Confirm with the user first. Requires the manage:apikey scope.',
)]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RevokeApiKeyTool extends Tool
{
    use ManagesApiKeys;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:100'],
        ]);

        if (($denied = $this->denyConnection($request)) instanceof Response) {
            return $denied;
        }

        $key = $this->ownedKeyOrError($request, $validated['id']);

        if ($key instanceof Response) {
            return $key;
        }

        if (($denied = $this->denyTooManyChanges($request)) instanceof Response) {
            return $denied;
        }

        $user = $this->member($request);

        try {
            ApiKeyService::revoke($user, $key, $this->connectionToken($request), via: 'mcp');
        } catch (ApiKeyException $apiKeyException) {
            return Response::error($apiKeyException->getMessage());
        }

        return Response::json(['revoked' => true, ...$this->describeKey($key)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('The key id from list_api_keys.')->required(),
        ];
    }
}
