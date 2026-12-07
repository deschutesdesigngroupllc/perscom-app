<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\ApiKeyException;
use App\Mcp\Tools\Concerns\ManagesApiKeys;
use App\Models\PassportToken;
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

#[Name('create_api_key')]
#[Title('Create API Key')]
#[Description(
    'Create a PERSCOM API key for the signed-in member. Request only the scopes the integration needs '
    .'(get_api_endpoint lists the scope for each endpoint); a key can never have scopes this connection lacks. '
    .'Keys expire after 90 days unless expires_in_days says otherwise (365 at most). The key is shown once. '
    .'Requires the manage:apikey scope.',
)]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class CreateApiKeyTool extends Tool
{
    use ManagesApiKeys;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.ApiKeyService::MAX_LIFETIME_DAYS],
        ], [
            'name.required' => 'Give the key a name that says what it is for, e.g. "Discord bot roster sync".',
            'scopes.required' => 'List the scopes the key needs, e.g. ["view:user"].',
            'expires_in_days.max' => 'A key can last at most '.ApiKeyService::MAX_LIFETIME_DAYS.' days.',
        ]);

        if (($denied = $this->denyConnection($request)) instanceof Response) {
            return $denied;
        }

        if (($denied = $this->denyTooManyChanges($request)) instanceof Response) {
            return $denied;
        }

        $user = $this->member($request);

        try {
            $result = ApiKeyService::create(
                user: $user,
                name: $validated['name'],
                scopes: $validated['scopes'],
                lifetimeDays: $validated['expires_in_days'] ?? null,
                grantor: $this->connectionToken($request),
                via: 'mcp',
            );
        } catch (ApiKeyException $apiKeyException) {
            return Response::error($apiKeyException->getMessage());
        }

        /** @var PassportToken $key */
        $key = $result->getToken();

        return Response::json($this->describeKey($key->refresh(), $result));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('What the key is for, e.g. "Website roster widget".')
                ->required(),
            'scopes' => $schema->array()
                ->items($schema->string())
                ->description('The scopes the key needs, e.g. ["view:user", "view:rank"].')
                ->required(),
            'expires_in_days' => $schema->integer()
                ->min(1)
                ->max(ApiKeyService::MAX_LIFETIME_DAYS)
                ->description('Days until the key expires. Defaults to 90.'),
        ];
    }
}
