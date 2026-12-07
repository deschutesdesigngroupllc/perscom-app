<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Scopes\EnabledScope;
use Eloquent;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/**
 * @mixin Eloquent
 */
trait CanBeEnabled
{
    protected static function bootCanBeEnabled(): void
    {
        static::addGlobalScope(new EnabledScope);
    }

    #[Scope]
    protected function enabled(Builder $query): void
    {
        $query->withoutGlobalScope(EnabledScope::class)->where('enabled', true);
    }

    #[Scope]
    protected function disabled(Builder $query): void
    {
        $query->withoutGlobalScope(EnabledScope::class)->where('enabled', false);
    }

    protected function initializeCanBeEnabled(): void
    {
        $this->mergeFillable(['enabled']);

        $this->mergeCasts([
            'enabled' => 'boolean',
        ]);
    }
}
