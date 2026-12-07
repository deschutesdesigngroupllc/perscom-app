<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ApiDocsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

use function sprintf;

#[Description('Refreshes the cached OpenAPI spec and docs index that the MCP server reads.')]
#[Signature('perscom:api-docs-refresh')]
class RefreshApiDocsCommand extends Command
{
    public function handle(): int
    {
        try {
            ApiDocsService::refreshSpec();
            ApiDocsService::refreshGuides();
        } catch (Throwable $throwable) {
            $this->components->error(sprintf('The API docs could not be refreshed: %s', $throwable->getMessage()));

            return static::FAILURE;
        }

        $this->components->info(sprintf(
            'Cached %d API operations and %d guides.',
            ApiDocsService::operations()->count(),
            ApiDocsService::guides()->count(),
        ));

        return static::SUCCESS;
    }
}
