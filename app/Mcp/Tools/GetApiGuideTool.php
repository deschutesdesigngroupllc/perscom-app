<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ReadsApiDocs;
use App\Services\ApiDocsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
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

#[Name('get_api_guide')]
#[Title('Get API Guide')]
#[Description(
    'Read a docs.perscom.io page as markdown, such as "api-reference/authentication", '
    .'"api-reference/authorization", "integrations/oauth" or "integrations/webhooks". Call without a slug to list '
    .'every guide. Endpoint reference pages are covered by get_api_endpoint.',
)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GetApiGuideTool extends Tool
{
    use ReadsApiDocs;

    /**
     * Long pages are cut to keep responses within a client's context.
     */
    protected int $maxLength = 40000;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'slug' => ['nullable', 'string', 'max:200'],
        ]);

        return $this->withApiDocs(function () use ($validated): Response|ResponseFactory {
            if (blank($validated['slug'] ?? null)) {
                return Response::json([
                    'guides' => ApiDocsService::guides()->all(),
                    'connection' => ApiDocsService::connection(),
                ]);
            }

            $page = ApiDocsService::guide($validated['slug']);

            if ($page === null) {
                return Response::error(
                    'There is no guide with that slug. Call get_api_guide without a slug to list the guides.',
                );
            }

            return Response::make([
                Response::text(Str::limit(
                    $page,
                    $this->maxLength,
                    "\n\n[Truncated. Read the rest on docs.perscom.io.]",
                )),
                Response::json(['connection' => ApiDocsService::connection()]),
            ]);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'slug' => $schema->string()->description(
                'The guide slug from the guide list or search_api, e.g. "api-reference/authentication". '
                .'Omit to list the guides.',
            ),
        ];
    }
}
