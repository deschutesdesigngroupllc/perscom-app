<?php

declare(strict_types=1);

namespace App\Support;

class TenantKey
{
    /**
     * Build a cache or lock key that only the current organization uses.
     */
    public static function make(string $name, int|string ...$parts): string
    {
        return collect([$name, tenant()?->getTenantKey() ?? 'central', ...$parts])->implode(':');
    }
}
