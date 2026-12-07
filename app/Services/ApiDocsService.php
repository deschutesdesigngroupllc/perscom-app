<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiDocsUnavailableException;
use App\Http\Middleware\InitializeTenancyByRequestData;
use App\Mcp\ApiResourceRegistry;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use JsonException;
use Laravel\Passport\Passport;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\RoutedServerRequestValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use Nyholm\Psr7\Factory\Psr17Factory;
use Orion\Http\Controllers\BaseController;
use ReflectionClass;
use Throwable;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * @phpstan-type Operation array{
 *     id: string,
 *     method: string,
 *     path: string,
 *     summary: string,
 *     description: ?string,
 *     tag: ?string,
 *     docs_url: string,
 *     pattern: string,
 * }
 * @phpstan-type ValidationResult array{
 *     valid: bool,
 *     operation: ?array<string, mixed>,
 *     errors: array<int, array{pointer: ?string, message: string}>,
 * }
 */
class ApiDocsService
{
    public const string SPEC_CACHE_KEY = 'api-docs:spec';

    public const string SPEC_FALLBACK_CACHE_KEY = 'api-docs:spec:last-good';

    public const string GUIDES_CACHE_KEY = 'api-docs:llms';

    public const string GUIDES_FALLBACK_CACHE_KEY = 'api-docs:llms:last-good';

    protected const int CACHE_HOURS = 24;

    protected const array METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * Get the decoded OpenAPI spec.
     *
     * @return array<string, mixed>
     *
     * @throws ApiDocsUnavailableException when the spec cannot be fetched or decoded
     */
    public static function spec(): array
    {
        return once(function (): array {
            try {
                return json_decode(static::specJson(), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $jsonException) {
                throw ApiDocsUnavailableException::spec($jsonException);
            }
        });
    }

    /**
     * Get the published OpenAPI spec, cached for a day.
     *
     * A failed refresh falls back to the last copy that was fetched successfully.
     *
     * @throws ApiDocsUnavailableException when the spec cannot be fetched and no last good copy exists
     */
    public static function specJson(): string
    {
        $cached = static::cache()->get(static::SPEC_CACHE_KEY);

        if (is_string($cached) && filled($cached)) {
            return $cached;
        }

        try {
            return static::refreshSpec();
        } catch (ConnectionException|RequestException|JsonException|ApiDocsUnavailableException $exception) {
            $fallback = static::cache()->get(static::SPEC_FALLBACK_CACHE_KEY);

            if (is_string($fallback) && filled($fallback)) {
                return $fallback;
            }

            throw ApiDocsUnavailableException::spec($exception);
        }
    }

    /**
     * Fetch the spec and store it, replacing the cached and last good copies.
     *
     * @throws ConnectionException when the spec host cannot be reached
     * @throws RequestException when the spec host answers with an error
     * @throws JsonException when the spec is not valid JSON
     * @throws ApiDocsUnavailableException when the spec documents no paths
     */
    public static function refreshSpec(): string
    {
        $json = Http::timeout(10)->acceptJson()->get(config('api.spec_url'))->throw()->body();

        /** @var array<string, mixed> $spec */
        $spec = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (blank(data_get($spec, 'paths'))) {
            throw ApiDocsUnavailableException::emptySpec();
        }

        static::cache()->put(static::SPEC_CACHE_KEY, $json, now()->addHours(static::CACHE_HOURS));
        static::cache()->forever(static::SPEC_FALLBACK_CACHE_KEY, $json);

        return $json;
    }

    /**
     * List every documented operation.
     *
     * Each is identified by its tag and summary, which is also its docs page path.
     *
     * @return Collection<int, Operation>
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     */
    public static function operations(): Collection
    {
        return once(function (): Collection {
            $occurrences = [];

            return collect(static::spec()['paths'] ?? [])
                ->flatMap(fn (array $methods, string $path): array => collect($methods)
                    ->filter(fn (mixed $definition, string $method): bool => in_array($method, static::METHODS, true)
                        && is_array($definition))
                    ->map(fn (array $definition, string $method): array => [
                        'path' => $path,
                        'method' => $method,
                        'definition' => $definition,
                    ])
                    ->values()
                    ->all())
                ->map(function (array $entry) use (&$occurrences): array {
                    $tag = Arr::first($entry['definition']['tags'] ?? []);
                    $summary = (string) ($entry['definition']['summary'] ?? '');
                    $slug = sprintf('%s/%s', Str::slug(is_string($tag) ? $tag : 'general'), Str::slug($summary));
                    $occurrences[$slug] = ($occurrences[$slug] ?? 0) + 1;

                    return static::operation(
                        $entry['path'],
                        $entry['method'],
                        $entry['definition'],
                        $slug,
                        $occurrences[$slug] > 1,
                    );
                })
                ->values();
        });
    }

    /**
     * Find a documented operation by its id.
     *
     * @return Operation|null
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     */
    public static function find(string $id): ?array
    {
        return static::operations()->firstWhere('id', $id);
    }

    /**
     * Find the documented operation a concrete request would hit.
     *
     * Literal segments win over placeholders, so /users/batch matches the batch endpoint.
     *
     * @return Operation|null
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     */
    public static function match(string $method, string $path): ?array
    {
        $path = static::normalizePath($path);

        return static::operations()
            ->filter(fn (array $operation): bool => $operation['method'] === Str::upper($method)
                && ($operation['path'] === $path || preg_match($operation['pattern'], $path) === 1))
            ->sortBy(fn (array $operation): int => mb_substr_count($operation['path'], '{'))
            ->first();
    }

    /**
     * Turn a path or full URL into a versioned API path such as /v2/users/1.
     */
    public static function normalizePath(string $path): string
    {
        $path = '/'.mb_trim((string) (parse_url($path, PHP_URL_PATH) ?? $path), '/');
        $first = Str::of($path)->ltrim('/')->before('/')->toString();

        return in_array($first, config('api.versions'), true) || $first === '{version}'
            ? $path
            : sprintf('/%s%s', config('api.version'), $path);
    }

    /**
     * Get the scope a token needs for an operation, or null when it is unknown.
     *
     * It is read from the API route's Orion controller and model, so it matches the API.
     *
     * @param  array{method: string, path: string}  $operation
     */
    public static function scopeFor(array $operation): ?string
    {
        $route = static::apiRoutes()->get(sprintf('%s %s', $operation['method'], static::routeKey($operation['path'])));

        if (! $route instanceof RoutingRoute) {
            return null;
        }

        $class = $route->getControllerClass();

        if (blank($class) || ! is_subclass_of($class, BaseController::class)) {
            return null;
        }

        /** @var ?string $model */
        $model = rescue(
            fn (): string => new ReflectionClass($class)->newInstanceWithoutConstructor()->resolveResourceModelClass(),
            report: false,
        );

        if (blank($model)) {
            return null;
        }

        $ability = match ($route->getActionMethod()) {
            'index', 'show', 'search' => 'view',
            'store', 'batchStore' => 'create',
            'destroy', 'batchDestroy', 'restore', 'batchRestore' => 'delete',
            default => 'update',
        };

        $scope = sprintf('%s:%s', $ability, Str::lower(class_basename($model)));

        return Passport::hasScope($scope) ? $scope : null;
    }

    /**
     * Search operations and docs guides by keyword.
     *
     * @return array{endpoints: array<int, array<string, mixed>>, guides: array<int, array<string, mixed>>}
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     */
    public static function search(string $query, int $limit = 10): array
    {
        $terms = Str::of($query)->lower()->explode(' ')
            ->map(fn (string $term): string => Str::singular(mb_trim($term, " \t\n\r\0\x0B,.?")))
            ->filter(fn (string $term): bool => Str::length($term) > 1)
            ->values();

        $score = fn (array $weights): int => $terms->sum(fn (string $term): int => collect($weights)
            ->sum(fn (int $weight, string $haystack): int => Str::contains(Str::lower($haystack), $term)
                ? $weight
                : 0));

        $endpoints = static::operations()
            ->map(fn (array $operation): array => [...$operation, 'score' => $score([
                $operation['summary'] => 3,
                (string) $operation['tag'] => 2,
                $operation['path'] => 2,
            ])])
            ->filter(fn (array $operation): bool => $operation['score'] > 0)
            ->sortByDesc('score')
            ->take($limit)
            ->map(fn (array $operation): array => [
                ...Arr::only($operation, ['id', 'method', 'path', 'summary']),
                'scope' => static::scopeFor($operation),
                'docs_url' => $operation['docs_url'],
            ])
            ->values()
            ->all();

        $guides = rescue(fn (): Collection => static::guides(), collect(), report: false)
            ->map(fn (array $guide): array => [...$guide, 'score' => $score([
                $guide['title'] => 3,
                (string) $guide['description'] => 1,
                $guide['slug'] => 1,
            ])])
            ->filter(fn (array $guide): bool => $guide['score'] > 0)
            ->sortByDesc('score')
            ->take(5)
            ->map(fn (array $guide): array => Arr::except($guide, 'score'))
            ->values()
            ->all();

        return ['endpoints' => $endpoints, 'guides' => $guides];
    }

    /**
     * Describe everything a client needs to call one operation.
     *
     * @param  Operation  $operation
     * @return array<string, mixed>
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     * @throws JsonException when the example body cannot be encoded for the curl command
     */
    public static function describe(array $operation): array
    {
        $spec = static::spec();
        $method = Str::lower($operation['method']);
        $definition = data_get($spec, ['paths', $operation['path'], $method], []);

        $parameters = collect([
            ...data_get($spec, ['paths', $operation['path'], 'parameters'], []),
            ...($definition['parameters'] ?? []),
        ])
            ->map(fn (array $parameter): mixed => static::resolve($parameter, 2))
            ->reject(fn (array $parameter): bool => ($parameter['name'] ?? null) === 'version')
            ->map(fn (array $parameter): array => Arr::only(
                $parameter,
                ['name', 'in', 'required', 'description', 'schema'],
            ))
            ->values()
            ->all();

        $bodySchema = data_get($definition, ['requestBody', 'content', 'application/json', 'schema']);
        $body = filled($bodySchema) ? static::resolve($bodySchema, 4) : null;
        $example = is_array($body) ? static::example($body, $method === 'patch') : null;

        $responses = collect($definition['responses'] ?? [])
            ->map(fn (array $response, string|int $status): array => collect([
                'description' => $response['description'] ?? null,
                'schema' => Str::startsWith((string) $status, '2')
                    ? static::resolve(data_get($response, ['content', 'application/json', 'schema']), 3)
                    : null,
            ])->filter()->all())
            ->all();

        $path = Str::replace('{version}', (string) config('api.version'), $operation['path']);
        $endpoint = static::registryResourceFor($operation['path']);

        return collect([
            'id' => $operation['id'],
            'method' => $operation['method'],
            'path' => $path,
            'summary' => $operation['summary'],
            'description' => $operation['description'],
            'scope' => static::scopeFor($operation),
            'docs_url' => $operation['docs_url'],
            'parameters' => $parameters,
            'request_body' => $body,
            'example_body' => $example,
            'responses' => $responses,
            'query_capabilities' => filled($endpoint) ? [
                ...ApiResourceRegistry::capabilities($endpoint),
                'note' => 'List endpoints accept include, limit and page query parameters. '
                    .'POST {endpoint}/search accepts filters, sort and search using these fields.',
            ] : null,
            'curl' => static::curl($operation['method'], $path, $example),
            'connection' => static::connection(),
        ])->filter(filled(...))->all();
    }

    /**
     * Validate a request against the spec without sending it.
     *
     * PATCH bodies are validated as partial updates, since the spec reuses the create schema.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|array<int, mixed>|null  $body
     * @return ValidationResult
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     * @throws JsonException when the body or the spec cannot be encoded for the validator
     */
    public static function validate(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $operation = static::match($method, $path);

        if (blank($operation)) {
            return [
                'valid' => false,
                'operation' => null,
                'errors' => [[
                    'pointer' => null,
                    'message' => sprintf(
                        'No documented endpoint matches %s %s. Use search_api to find the right one.',
                        Str::upper($method),
                        static::normalizePath($path),
                    ),
                ]],
            ];
        }

        $factory = new Psr17Factory;
        $server = mb_rtrim((string) data_get(static::spec(), 'servers.0.url', config('api.url')), '/');
        $uri = sprintf('%s%s', $server, static::normalizePath($path));

        $request = $factory
            ->createServerRequest($operation['method'], filled($query) ? $uri.'?'.http_build_query($query) : $uri)
            ->withQueryParams($query)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Authorization', 'Bearer validation');

        if ($body !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($factory->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        }

        $summary = Arr::only($operation, ['id', 'method', 'path', 'summary', 'docs_url']);

        try {
            static::validator()->validate(
                new OperationAddress($operation['path'], Str::lower($operation['method'])),
                $request,
            );
        } catch (ValidationFailed $validationFailed) {
            return [
                'valid' => false,
                'operation' => $summary,
                'errors' => [static::describeFailure($validationFailed)],
            ];
        }

        return ['valid' => true, 'operation' => $summary, 'errors' => []];
    }

    /**
     * List the docs site's guides from llms.txt, leaving out endpoint pages.
     *
     * @return Collection<int, array{title: string, slug: string, url: string, description: ?string}>
     *
     * @throws ApiDocsUnavailableException when the index and its last good copy are unavailable
     */
    public static function guides(): Collection
    {
        return Str::of(static::guidesIndex())
            ->explode("\n")
            ->map(fn (string $line): ?array => preg_match(
                '/^- \[(?<title>[^\]]+)\]\((?<url>[^)]+)\)(?::\s*(?<description>.+))?$/',
                mb_trim($line),
                $match,
            ) === 1 ? $match : null)
            ->filter()
            ->map(fn (array $match): array => [
                'title' => $match['title'],
                'slug' => Str::of((string) parse_url($match['url'], PHP_URL_PATH))
                    ->trim('/')
                    ->beforeLast('.md')
                    ->toString(),
                'url' => Str::beforeLast($match['url'], '.md'),
                'description' => filled($match['description'] ?? null) ? $match['description'] : null,
            ])
            ->reject(fn (array $guide): bool => Str::startsWith($guide['slug'], 'api-reference/endpoints/'))
            ->unique('slug')
            ->values();
    }

    /**
     * Fetch the docs index, replacing the cached and last good copies.
     *
     * @throws ApiDocsUnavailableException when the index cannot be fetched
     */
    public static function refreshGuides(): string
    {
        $url = sprintf('%s/llms.txt', mb_rtrim((string) config('api.docs_url'), '/'));

        try {
            $index = Http::timeout(10)->get($url)->throw()->body();
        } catch (ConnectionException|RequestException $exception) {
            throw ApiDocsUnavailableException::docs($url, $exception);
        }

        static::cache()->put(static::GUIDES_CACHE_KEY, $index, now()->addHours(static::CACHE_HOURS));
        static::cache()->forever(static::GUIDES_FALLBACK_CACHE_KEY, $index);

        return $index;
    }

    /**
     * Get a guide as markdown.
     *
     * Only pages listed in llms.txt can be read, so the slug cannot fetch anything else.
     *
     * @throws ApiDocsUnavailableException when the index or the page cannot be fetched
     */
    public static function guide(string $slug): ?string
    {
        $slug = Str::of($slug)->trim('/')->beforeLast('.md')->toString();

        if (static::guides()->doesntContain('slug', $slug)) {
            return null;
        }

        return static::fetchCached(
            sprintf('api-docs:page:%s', $slug),
            sprintf('%s/%s.md', mb_rtrim((string) config('api.docs_url'), '/'), $slug),
        );
    }

    /**
     * Describe how to reach the API for the current organization.
     *
     * @return array{base_url: string, headers: array<string, string>, docs_url: string, spec_url: string}
     */
    public static function connection(): array
    {
        $tenantKey = tenancy()->initialized ? tenant()?->getTenantKey() : null;

        return [
            'base_url' => sprintf('%s/%s', mb_rtrim((string) config('api.url'), '/'), config('api.version')),
            'headers' => collect([
                'Authorization' => 'Bearer <API key>',
                'Accept' => 'application/json',
                InitializeTenancyByRequestData::$header => filled($tenantKey) ? (string) $tenantKey : null,
            ])->filter()->all(),
            'docs_url' => mb_rtrim((string) config('api.docs_url'), '/').'/api-reference/introduction',
            'spec_url' => route('api.spec'),
        ];
    }

    /**
     * Build an operation entry from its spec definition.
     *
     * @param  array<string, mixed>  $definition
     * @return Operation
     */
    protected static function operation(
        string $path,
        string $method,
        array $definition,
        string $slug,
        bool $duplicate,
    ): array {
        $tag = Arr::first($definition['tags'] ?? []);
        $description = $definition['description'] ?? null;

        return [
            'id' => $duplicate ? sprintf('%s-%s', $slug, $method) : $slug,
            'method' => Str::upper($method),
            'path' => $path,
            'summary' => (string) ($definition['summary'] ?? ''),
            'description' => is_string($description) ? $description : null,
            'tag' => is_string($tag) ? $tag : null,
            'docs_url' => sprintf(
                '%s/api-reference/endpoints/%s',
                mb_rtrim((string) config('api.docs_url'), '/'),
                $slug,
            ),
            'pattern' => '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($path, '#')).'$#',
        ];
    }

    /**
     * Get the untagged cache store, since every organization shares the docs.
     */
    protected static function cache(): Repository
    {
        return Cache::store();
    }

    /**
     * Get the guides index, or its last good copy when a refresh fails.
     *
     * @throws ApiDocsUnavailableException when the index and its last good copy are unavailable
     */
    protected static function guidesIndex(): string
    {
        $cached = static::cache()->get(static::GUIDES_CACHE_KEY);

        if (is_string($cached) && filled($cached)) {
            return $cached;
        }

        try {
            return static::refreshGuides();
        } catch (ApiDocsUnavailableException $apiDocsUnavailableException) {
            $fallback = static::cache()->get(static::GUIDES_FALLBACK_CACHE_KEY);

            if (is_string($fallback) && filled($fallback)) {
                return $fallback;
            }

            throw $apiDocsUnavailableException;
        }
    }

    /**
     * Fetch a docs page, cached for a day.
     *
     * @throws ApiDocsUnavailableException when the page cannot be fetched
     */
    protected static function fetchCached(string $key, string $url): string
    {
        $cached = static::cache()->get($key);

        if (is_string($cached) && filled($cached)) {
            return $cached;
        }

        try {
            $body = Http::timeout(10)->get($url)->throw()->body();
        } catch (ConnectionException|RequestException $exception) {
            throw ApiDocsUnavailableException::docs($url, $exception);
        }

        static::cache()->put($key, $body, now()->addHours(static::CACHE_HOURS));

        return $body;
    }

    /**
     * Build the request validator from the spec with relaxed PATCH bodies.
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     * @throws JsonException when the relaxed spec cannot be encoded
     */
    protected static function validator(): RoutedServerRequestValidator
    {
        return once(fn (): RoutedServerRequestValidator => new ValidatorBuilder()
            ->fromJson(json_encode(static::relaxPatchBodies(static::spec()), JSON_THROW_ON_ERROR))
            ->getRoutedRequestValidator());
    }

    /**
     * Give every PATCH body a copy of its schema without required fields.
     *
     * A literal {key} property in keyed batch bodies becomes additionalProperties.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    protected static function relaxPatchBodies(array $spec): array
    {
        $components = data_get($spec, 'components.schemas', []);

        $relax = function (mixed $schema) use (&$relax, &$components): mixed {
            if (! is_array($schema)) {
                return $schema;
            }

            if (is_string($schema['$ref'] ?? null)) {
                $name = Str::afterLast($schema['$ref'], '/');
                $partial = $name.'Partial';

                if (! isset($components[$partial])) {
                    $components[$partial] = [];
                    $components[$partial] = $relax($components[$name] ?? []);
                }

                return ['$ref' => '#/components/schemas/'.$partial];
            }

            $schema = Arr::except($schema, 'required');

            if (isset($schema['properties']['{key}'])) {
                $schema['additionalProperties'] = $schema['properties']['{key}'];
                unset($schema['properties']['{key}']);
            }

            return collect($schema)
                ->map(fn (mixed $value, string $key): mixed => match ($key) {
                    'properties' => collect($value)->map(fn (mixed $property): mixed => $relax($property))->all(),
                    'items', 'additionalProperties' => $relax($value),
                    default => $value,
                })
                ->all();
        };

        $paths = collect($spec['paths'] ?? [])
            ->map(function (array $operations) use ($relax): array {
                $schema = $operations['patch']['requestBody']['content']['application/json']['schema'] ?? null;

                return $schema === null
                    ? $operations
                    : data_set($operations, 'patch.requestBody.content.application/json.schema', $relax($schema));
            })
            ->all();

        $spec['paths'] = $paths;
        data_set($spec, 'components.schemas', $components);

        return $spec;
    }

    /**
     * Describe a validation failure with a JSON pointer to the field at fault.
     *
     * @return array{pointer: ?string, message: string}
     */
    protected static function describeFailure(ValidationFailed $exception): array
    {
        /** @var ?SchemaMismatch $mismatch */
        $mismatch = static::exceptionChain($exception)
            ->first(fn (Throwable $throwable): bool => $throwable instanceof SchemaMismatch);
        $crumbs = $mismatch?->dataBreadCrumb()?->buildChain() ?? [];

        return [
            'pointer' => filled($crumbs) ? '/'.collect($crumbs)->implode('/') : null,
            'message' => Str::after(
                $mismatch?->getMessage() ?? $exception->getMessage(),
                'Keyword validation failed: ',
            ),
        ];
    }

    /**
     * List an exception followed by every exception it wraps.
     *
     * @return Collection<int, Throwable>
     */
    protected static function exceptionChain(Throwable $throwable): Collection
    {
        $previous = $throwable->getPrevious();

        return collect([$throwable])->merge($previous instanceof Throwable ? static::exceptionChain($previous) : []);
    }

    /**
     * Resolve local $refs to a bounded depth.
     *
     * Deeper or circular references are left as $ref.
     *
     * @param  array<int|string, mixed>  $seen
     *
     * @throws ApiDocsUnavailableException when the spec cannot be loaded
     */
    protected static function resolve(mixed $node, int $depth, array $seen = []): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        if (is_string($node['$ref'] ?? null)) {
            $reference = $node['$ref'];

            if ($depth <= 0 || in_array($reference, $seen, true) || ! Str::startsWith($reference, '#/')) {
                return ['$ref' => $reference];
            }

            $target = data_get(static::spec(), Str::of($reference)->after('#/')->explode('/')->all());

            return static::resolve($target, $depth - 1, [...$seen, $reference]);
        }

        return collect($node)->map(fn (mixed $value): mixed => static::resolve($value, $depth, $seen))->all();
    }

    /**
     * Build an example value from a resolved schema.
     *
     * Objects get their required fields, or every writable field for a partial update.
     *
     * @param  array<string, mixed>  $schema
     */
    protected static function example(array $schema, bool $partial = false, int $depth = 4): mixed
    {
        if (array_key_exists('example', $schema)) {
            return $schema['example'];
        }

        if (filled($schema['enum'] ?? null)) {
            return Arr::first($schema['enum']);
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : null);

        return match ($type) {
            'object' => static::exampleObject($schema, $partial, $depth),
            'array' => $depth > 0 && is_array($schema['items'] ?? null)
                ? [static::example($schema['items'], $partial, $depth - 1)]
                : [],
            'integer' => $schema['default'] ?? 1,
            'number' => $schema['default'] ?? 1.5,
            'boolean' => $schema['default'] ?? true,
            'string' => $schema['default'] ?? match ($schema['format'] ?? null) {
                'date-time' => '2026-01-01T00:00:00Z',
                'date' => '2026-01-01',
                'email' => 'member@example.com',
                'uri', 'url' => 'https://example.com',
                default => 'string',
            },
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    protected static function exampleObject(array $schema, bool $partial, int $depth): object
    {
        $properties = collect($schema['properties'] ?? [])
            ->filter(fn (mixed $property): bool => is_array($property)
                && ! ($property['readOnly'] ?? false)
                && ! isset($property['$ref']));

        $required = $partial ? [] : ($schema['required'] ?? []);
        $selected = filled($required) ? $properties->only($required) : $properties;

        return (object) ($depth > 0
            ? $selected->map(fn (array $property): mixed => static::example($property, $partial, $depth - 1))->all()
            : []);
    }

    /**
     * Build a curl command for an operation in this organization.
     *
     * @throws JsonException when the body cannot be encoded
     */
    protected static function curl(string $method, string $path, mixed $body): string
    {
        $connection = static::connection();

        $headers = collect($connection['headers'])
            ->map(fn (string $value, string $name): string => sprintf(
                '  -H "%s: %s"',
                $name,
                $name === 'Authorization' ? 'Bearer $PERSCOM_API_KEY' : $value,
            ))
            ->values();

        $lines = collect([sprintf('curl -X %s "%s%s"', $method, Str::beforeLast($connection['base_url'], '/'), $path)])
            ->merge($headers);

        if ($body !== null) {
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $lines
                ->push('  -H "Content-Type: application/json"')
                ->push(sprintf("  -d '%s'", Str::replace("'", "'\\''", $json)));
        }

        return $lines->implode(" \\\n");
    }

    /**
     * Find the registry resource an operation lists, shows or searches.
     */
    protected static function registryResourceFor(string $path): ?string
    {
        $segments = Str::of($path)->trim('/')->explode('/')->slice(1)->values();

        if ($segments->isEmpty() || $segments->count() > 2) {
            return null;
        }

        return collect(ApiResourceRegistry::all())
            ->filter(fn (array $resource): bool => $resource['endpoint'] === $segments->first())
            ->keys()
            ->first();
    }

    /**
     * Key the API routes by method and placeholder-free URI.
     *
     * @return Collection<string, RoutingRoute>
     */
    protected static function apiRoutes(): Collection
    {
        return once(fn (): Collection => collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => Str::startsWith((string) $route->getName(), 'api.'))
            ->flatMap(fn (RoutingRoute $route): array => collect($route->methods())
                ->reject(fn (string $method): bool => $method === 'HEAD')
                ->mapWithKeys(fn (string $method): array => [
                    sprintf('%s %s', $method, static::routeKey($route->uri())) => $route,
                ])
                ->all()));
    }

    /**
     * Replace a URI's placeholders with {} so spec and route paths match.
     */
    protected static function routeKey(string $uri): string
    {
        return mb_trim((string) preg_replace('/\{[^}]+\}/', '{}', $uri), '/');
    }
}
