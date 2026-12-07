<?php

declare(strict_types=1);

namespace App\Filament\Actions\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;

trait ResolvesMember
{
    /**
     * Resolve the member an action targets from its record or owner record.
     */
    public static function resolveMember(?Model $record, Component $livewire): ?User
    {
        if ($record instanceof User) {
            return $record;
        }

        $owner = method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord() : null;

        return $owner instanceof User ? $owner : null;
    }
}
