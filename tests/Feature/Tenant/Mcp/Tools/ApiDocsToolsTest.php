<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Mcp\Tools;

use App\Mcp\ApiResourceRegistry;
use App\Services\ApiDocsService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Tenant\Mcp\McpTestCase;

class ApiDocsToolsTest extends McpTestCase
{
    public function test_search_finds_endpoints_with_their_scope_and_guides(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('search_api', ['query' => 'create announcement'], $this->apiKey()));

        $this->assertSame('announcements/create-announcement', $result['endpoints'][0]['id']);
        $this->assertSame('POST', $result['endpoints'][0]['method']);
        $this->assertSame('create:announcement', $result['endpoints'][0]['scope']);
        $this->assertSame(
            'https://docs.perscom.io/api-reference/endpoints/announcements/create-announcement',
            $result['endpoints'][0]['docs_url'],
        );
        $this->assertSame((string) $this->tenant->getTenantKey(), $result['connection']['headers']['X-Perscom-Id']);
    }

    public function test_search_returns_guides_but_not_endpoint_pages_as_guides(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('search_api', ['query' => 'authentication'], $this->apiKey()));

        $this->assertSame(['api-reference/authentication'], collect($result['guides'])->pluck('slug')->all());
    }

    public function test_get_endpoint_describes_the_request_and_builds_a_curl_command(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool(
            'get_api_endpoint',
            ['id' => 'announcements/create-announcement'],
            $this->apiKey(),
        ));

        $this->assertSame('/v2/announcements', $result['path']);
        $this->assertSame('create:announcement', $result['scope']);
        $this->assertSame(['title', 'content', 'color'], $result['request_body']['required']);
        $this->assertEquals(['title' => 'string', 'content' => 'string', 'color' => 'string'], $result['example_body']);
        $this->assertSame(
            ['id', 'title'],
            array_keys($result['responses']['201']['schema']['properties']['data']['properties']),
        );
        $this->assertStringContainsString('curl -X POST "'.config('api.url').'/v2/announcements"', $result['curl']);
        $this->assertStringContainsString('X-Perscom-Id: '.$this->tenant->getTenantKey(), $result['curl']);
        $this->assertStringNotContainsString(
            '"id"',
            $result['curl'],
            'Read-only fields should not be in the example body.',
        );

        $capabilities = $result['query_capabilities'];
        unset($capabilities['note']);

        $this->assertSame(ApiResourceRegistry::capabilities('announcements'), $capabilities);
        $this->assertNotEmpty($capabilities['filterable']);
    }

    public function test_get_endpoint_matches_a_concrete_path(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool(
            'get_api_endpoint',
            ['method' => 'DELETE', 'path' => '/announcements/12'],
            $this->apiKey(),
        ));

        $this->assertSame('announcements/delete-announcement', $result['id']);
        $this->assertSame('delete:announcement', $result['scope']);
    }

    public function test_get_endpoint_reports_an_unknown_endpoint(): void
    {
        $this->fakeApiDocs();

        $error = $this->toolError($this->callTool(
            'get_api_endpoint',
            ['method' => 'GET', 'path' => '/nothing-here'],
            $this->apiKey(),
        ));

        $this->assertStringContainsString('search_api', $error);
    }

    public function test_validate_accepts_a_valid_request(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'POST',
            'path' => '/announcements',
            'body' => ['title' => 'Range Day', 'content' => 'Saturday', 'color' => '#22c55e'],
        ], $this->apiKey(['create:announcement'])));

        $this->assertTrue($result['valid']);
        $this->assertSame([], $result['errors']);
        $this->assertArrayNotHasKey('warning', $result);
        $this->assertSame((string) $this->tenant->getTenantKey(), $result['connection']['headers']['X-Perscom-Id']);
        $this->assertSame(config('api.url').'/'.config('api.version'), $result['connection']['base_url']);
    }

    public function test_validate_reports_a_missing_field_with_its_pointer(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'POST',
            'path' => '/v2/announcements',
            'body' => ['title' => 'Range Day', 'content' => 'Saturday'],
        ], $this->apiKey(['create:announcement'])));

        $this->assertFalse($result['valid']);
        $this->assertSame('/color', $result['errors'][0]['pointer']);
        $this->assertStringContainsString("Required property 'color'", $result['errors'][0]['message']);
    }

    public function test_validate_reports_a_wrong_type(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'PATCH',
            'path' => '/announcements/4',
            'body' => ['title' => 42],
        ], $this->apiKey()));

        $this->assertFalse($result['valid']);
        $this->assertSame('/title', $result['errors'][0]['pointer']);
    }

    public function test_validate_treats_patch_bodies_as_partial_updates(): void
    {
        $this->fakeApiDocs();

        $single = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'PATCH',
            'path' => '/announcements/4',
            'body' => ['enabled' => false],
        ], $this->apiKey()));

        $batch = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'PATCH',
            'path' => '/announcements/batch',
            'body' => ['resources' => ['4' => ['enabled' => false], '5' => ['title' => 'Renamed']]],
        ], $this->apiKey()));

        $this->assertTrue($single['valid']);
        $this->assertTrue($batch['valid']);
        $this->assertSame('announcements/update-a-batch-of-announcements', $batch['operation']['id']);
    }

    public function test_validate_keeps_empty_objects_as_objects(): void
    {
        $this->fakeApiDocs();

        $single = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'PATCH',
            'path' => '/announcements/4',
            'body' => (object) [],
        ], $this->apiKey()));

        $batch = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'PATCH',
            'path' => '/announcements/batch',
            'body' => ['resources' => (object) []],
        ], $this->apiKey()));

        $this->assertTrue($single['valid'], json_encode($single['errors'], JSON_THROW_ON_ERROR));
        $this->assertTrue($batch['valid'], json_encode($batch['errors'], JSON_THROW_ON_ERROR));
    }

    public function test_validate_warns_when_the_connection_lacks_the_scope(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('validate_api_request', [
            'method' => 'DELETE',
            'path' => '/announcements/4',
        ], $this->apiKey(['view:announcement'])));

        $this->assertTrue($result['valid']);
        $this->assertSame('delete:announcement', $result['scope']);
        $this->assertStringContainsString('delete:announcement', $result['warning']);
    }

    public function test_guide_returns_a_listed_page_as_markdown(): void
    {
        $this->fakeApiDocs();

        $response = $this->callTool('get_api_guide', ['slug' => 'api-reference/authentication'], $this->apiKey())
            ->assertOk()
            ->assertJsonPath('result.isError', false);

        $this->assertStringContainsString('# Authentication', (string) $response->json('result.content.0.text'));

        $connection = json_decode((string) $response->json('result.content.1.text'), true)['connection'];

        $this->assertSame((string) $this->tenant->getTenantKey(), $connection['headers']['X-Perscom-Id']);
    }

    public function test_guide_lists_guides_without_a_slug(): void
    {
        $this->fakeApiDocs();

        $result = $this->toolJson($this->callTool('get_api_guide', [], $this->apiKey()));

        $this->assertSame(
            ['docs/introduction', 'api-reference/authentication', 'integrations/webhooks'],
            collect($result['guides'])->pluck('slug')->all(),
        );
        $this->assertSame((string) $this->tenant->getTenantKey(), $result['connection']['headers']['X-Perscom-Id']);
    }

    public function test_guide_refuses_a_page_that_is_not_in_the_index(): void
    {
        $this->fakeApiDocs();

        $error = $this->toolError($this->callTool(
            'get_api_guide',
            ['slug' => 'https://example.com/secrets'],
            $this->apiKey(),
        ));

        $this->assertStringContainsString('no guide with that slug', $error);
        Http::assertNotSent(fn (Request $request): bool => Str::contains($request->url(), 'example.com'));
    }

    public function test_the_last_good_spec_is_served_when_a_refresh_fails(): void
    {
        Http::fake([
            config('api.spec_url') => Http::sequence()
                ->push($this->fixture('openapi.json'))
                ->push('Server Error', 500),
            config('api.docs_url').'/llms.txt' => Http::response($this->fixture('llms.txt')),
        ]);

        ApiDocsService::refreshSpec();
        Cache::store()->forget(ApiDocsService::SPEC_CACHE_KEY);

        $result = $this->toolJson($this->callTool('search_api', ['query' => 'announcement'], $this->apiKey()));

        $this->assertNotEmpty($result['endpoints']);
        Http::assertSentCount(3);
        $this->assertNull(Cache::store()->get(ApiDocsService::SPEC_CACHE_KEY), 'The failed refresh was not cached.');
    }

    public function test_the_last_good_guides_are_served_when_a_refresh_fails(): void
    {
        Http::fake([
            config('api.spec_url') => Http::response($this->fixture('openapi.json')),
            config('api.docs_url').'/llms.txt' => Http::sequence()
                ->push($this->fixture('llms.txt'))
                ->push('Server Error', 500),
        ]);

        ApiDocsService::refreshGuides();
        Cache::store()->forget(ApiDocsService::GUIDES_CACHE_KEY);

        $result = $this->toolJson($this->callTool('get_api_guide', [], $this->apiKey()));

        $this->assertCount(3, $result['guides']);
        Http::assertSent(fn (Request $request): bool => Str::endsWith($request->url(), '/llms.txt'));
    }

    public function test_an_unreachable_spec_is_reported_to_the_client(): void
    {
        Http::fake(['*' => Http::response('Server Error', 500)]);

        $error = $this->toolError($this->callTool('search_api', ['query' => 'announcement'], $this->apiKey()));

        $this->assertStringContainsString('could not be loaded', $error);
    }

    protected function fakeApiDocs(): void
    {
        Http::fake([
            config('api.spec_url') => Http::response($this->fixture('openapi.json')),
            config('api.docs_url').'/llms.txt' => Http::response($this->fixture('llms.txt')),
            config('api.docs_url').'/api-reference/authentication.md' => Http::response(
                "# Authentication\n\nSend your API key as a bearer token.",
            ),
        ]);
    }

    protected function fixture(string $name): string
    {
        return File::get(base_path('tests/Fixtures/ApiDocs/'.$name));
    }
}
