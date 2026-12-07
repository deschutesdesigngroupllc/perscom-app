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

#[Name('get_api_endpoint')]
#[Title('Get API Endpoint')]
#[Description(
    'Get everything needed to call one PERSCOM REST API endpoint: parameters, request body schema, an example '
    .'body, responses, the scope an API key needs, filter and include options, and a curl command for this '
    .'organization. Identify the endpoint by the id from search_api, or by method and path.',
)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GetApiEndpointTool extends Tool
{
    use ReadsApiDocs;

    public function handle(Request $request): Response|ResponseFactory
    {
        $identify = 'Pass the endpoint id from search_api, or a method and path such as GET /users/1.';

        $validated = $request->validate([
            'id' => ['required_without:path', 'nullable', 'string', 'max:200'],
            'method' => [
                'required_with:path',
                'nullable',
                'string',
                'in:GET,POST,PUT,PATCH,DELETE,get,post,put,patch,delete',
            ],
            'path' => ['required_without:id', 'nullable', 'string', 'max:500'],
        ], [
            'id.required_without' => $identify,
            'path.required_without' => $identify,
            'method.required_with' => 'Pass the HTTP method with the path.',
        ]);

        return $this->withApiDocs(function () use ($validated): Response {
            $operation = filled($validated['id'] ?? null)
                ? ApiDocsService::find($validated['id'])
                : ApiDocsService::match($validated['method'], $validated['path']);

            if (blank($operation)) {
                return Response::error('No documented endpoint matches. Use search_api to find the right one.');
            }

            return Response::json(ApiDocsService::describe($operation));
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('The endpoint id from search_api, e.g. "users/get-user".'),
            'method' => $schema->string()
                ->enum(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])
                ->description('The HTTP method, when looking up by path.'),
            'path' => $schema->string()->description(
                'The request path, with or without the version, e.g. "/users/1" or "/v2/users/1/rank-records".',
            ),
        ];
    }
}
