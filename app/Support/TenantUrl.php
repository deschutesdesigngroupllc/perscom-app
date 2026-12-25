<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Tenant;

class TenantUrl
{
    /**
     * Build an absolute URL on the organization's own domain.
     *
     * Discord requests arrive on the central domain, so the current host cannot be used there.
     */
    public static function to(string $path): string
    {
        $tenant = tenant();

        if ($tenant instanceof Tenant && filled($tenant->url)) {
            return mb_rtrim((string) $tenant->url, '/').$path;
        }

        return url($path);
    }
}
