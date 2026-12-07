<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ReadsApiDocs;
use App\Models\User;
use App\Services\ApiDocsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

use function sprintf;

#[Name('validate_api_request')]
#[Title('Validate API Request')]
#[Description(
    'Check a PERSCOM REST API request against the published OpenAPI schema without sending it. Reports the first '
    .'problem with a JSON pointer to the field; fix it and validate again. PATCH bodies are checked as partial '
    .'updates. Nothing is created or changed.',
)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ValidateApiRequestTool extends Tool
{
    use ReadsApiDocs;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'method' => ['required', 'string', 'in:GET,POST,PUT,PATCH,DELETE,get,post,put,patch,delete'],
            'path' => ['required', 'string', 'max:500'],
            'query' => ['nullable', 'array'],
            'body' => ['nullable', 'array'],
        ], [
            'method.in' => 'The method must be GET, POST, PUT, PATCH or DELETE.',
        ]);

        return $this->withApiDocs(function () use ($validated, $request): Response {
            $result = ApiDocsService::validate(
                $validated['method'],
                $validated['path'],
                $validated['query'] ?? [],
                $validated['body'] ?? null,
            );

            $operation = ApiDocsService::match($validated['method'], $validated['path']);
            $scope = filled($operation) ? ApiDocsService::scopeFor($operation) : null;
            $user = $request->user();

            return Response::json(collect([
                ...$result,
                'scope' => $scope,
                'warning' => filled($scope) && $user instanceof User && $user->token()?->cant($scope)
                    ? sprintf(
                        'The request is checked against the schema only. An API key needs the "%s" scope to send '
                        .'it, and this connection does not have it.',
                        $scope,
                    )
                    : null,
                'connection' => ApiDocsService::connection(),
            ])->reject(fn (mixed $value): bool => $value === null)->all());
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'method' => $schema->string()
                ->enum(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])
                ->description('The HTTP method.')
                ->required(),
            'path' => $schema->string()
                ->description('The request path, with or without the version, e.g. "/announcements" or "/v2/users/1".')
                ->required(),
            'query' => $schema->object()->description('Query string parameters, e.g. {"include": "rank,unit"}.'),
            'body' => $schema->object()->description('The JSON request body.'),
        ];
    }
}
