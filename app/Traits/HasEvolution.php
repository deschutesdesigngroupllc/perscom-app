<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Evolution;
use Eloquent;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin Eloquent
 */
trait HasEvolution
{
    /**
     * Get the evolution that produced the record, if one did.
     *
     * @return BelongsTo<Evolution, $this>
     */
    public function evolution(): BelongsTo
    {
        return $this->belongsTo(Evolution::class);
    }

    protected function initializeHasEvolution(): void
    {
        $this->mergeFillable(['evolution_id']);
    }
}
