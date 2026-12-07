<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ReadsApiDocs;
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

#[Name('search_api')]
#[Title('Search API')]
#[Description(
    'Search the PERSCOM REST API reference and docs.perscom.io guides by keyword, e.g. "create award record" or '
    .'"authentication". Returns matching endpoints with the scope each needs and its docs link, plus related '
    .'guides. Use get_api_endpoint for full detail on one endpoint.',
)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SearchApiTool extends Tool
{
    use ReadsApiDocs;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:25'],
        ], [
            'query.required' => 'Describe what you want to do with the API, e.g. "list users in a unit".',
        ]);

        return $this->withApiDocs(fn (): Response => Response::json([
            ...ApiDocsService::search($validated['query'], (int) ($validated['limit'] ?? 10)),
            'connection' => ApiDocsService::connection(),
        ]));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('Keywords describing the task, e.g. "update a user\'s rank".')
                ->required(),
            'limit' => $schema->integer()
                ->min(1)
                ->max(25)
                ->description('The most endpoints to return. Defaults to 10.'),
        ];
    }
}
