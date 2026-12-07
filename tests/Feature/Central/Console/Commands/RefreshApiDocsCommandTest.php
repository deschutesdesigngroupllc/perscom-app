<?php

declare(strict_types=1);

namespace Tests\Feature\Central\Console\Commands;

use App\Services\ApiDocsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Central\CentralTestCase;

class RefreshApiDocsCommandTest extends CentralTestCase
{
    public function test_command_caches_the_spec_and_guides(): void
    {
        Http::fake([
            config('api.spec_url') => Http::response($this->fixture('openapi.json')),
            config('api.docs_url').'/llms.txt' => Http::response($this->fixture('llms.txt')),
        ]);

        $this->artisan('perscom:api-docs-refresh')
            ->expectsOutputToContain('guides')
            ->assertSuccessful();

        $this->assertSame($this->fixture('openapi.json'), Cache::store()->get(ApiDocsService::SPEC_CACHE_KEY));
        $this->assertSame($this->fixture('openapi.json'), Cache::store()->get(ApiDocsService::SPEC_FALLBACK_CACHE_KEY));
        $this->assertSame($this->fixture('llms.txt'), Cache::store()->get(ApiDocsService::GUIDES_CACHE_KEY));
        $this->assertSame($this->fixture('llms.txt'), Cache::store()->get(ApiDocsService::GUIDES_FALLBACK_CACHE_KEY));
    }

    public function test_command_fails_and_keeps_the_last_good_spec_when_the_host_is_down(): void
    {
        Cache::store()->forever(ApiDocsService::SPEC_FALLBACK_CACHE_KEY, 'last good');

        Http::fake(['*' => Http::response('Server Error', 500)]);

        $this->artisan('perscom:api-docs-refresh')
            ->expectsOutputToContain('could not be refreshed')
            ->assertFailed();

        $this->assertSame('last good', Cache::store()->get(ApiDocsService::SPEC_FALLBACK_CACHE_KEY));
        $this->assertNull(Cache::store()->get(ApiDocsService::SPEC_CACHE_KEY));
    }

    public function test_command_fails_when_the_spec_documents_no_paths(): void
    {
        Http::fake([config('api.spec_url') => Http::response(['openapi' => '3.1.0', 'paths' => []])]);

        $this->artisan('perscom:api-docs-refresh')
            ->expectsOutputToContain('no paths')
            ->assertFailed();

        $this->assertNull(Cache::store()->get(ApiDocsService::SPEC_CACHE_KEY));
    }

    protected function fixture(string $name): string
    {
        return File::get(base_path('tests/Fixtures/ApiDocs/'.$name));
    }
}
