<?php

declare(strict_types=1);

namespace App\Traits\Filament;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Arr;

/**
 * @mixin CreateRecord
 */
trait SetsUserFromRequestQuery
{
    /**
     * Prefill the member field from the create-page query string.
     */
    public function mountSetsUserFromRequestQuery(): void
    {
        $ids = collect(Arr::wrap(request()->query('user_id')))
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $livewire = $this->form->getLivewire();
        $statePath = $this->form->getStatePath();
        data_set($livewire, $statePath.'.user_id', $ids->all());
    }
}
