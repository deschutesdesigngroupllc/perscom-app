<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Exceptions\ApiDocsUnavailableException;
use Closure;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

trait ReadsApiDocs
{
    /**
     * Run a docs lookup, reporting an unreachable docs site as an error.
     *
     * @param  Closure(): (Response|ResponseFactory)  $callback
     */
    protected function withApiDocs(Closure $callback): Response|ResponseFactory
    {
        try {
            return $callback();
        } catch (ApiDocsUnavailableException $apiDocsUnavailableException) {
            return Response::error($apiDocsUnavailableException->getMessage());
        }
    }
}
