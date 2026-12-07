<?php

declare(strict_types=1);

use App\Models\Page;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use TimoKoerber\LaravelOneTimeOperations\OneTimeOperation;

return new class extends OneTimeOperation
{
    public function process(): void
    {
        tenancy()->runForMultiple(Tenant::all(), function (): void {
            Page::query()
                ->where('icon', 'not like', 'heroicon-%')
                ->where(fn (Builder $query): Builder => $query
                    ->where('icon', 'like', 'o-%')
                    ->orWhere('icon', 'like', 's-%')
                    ->orWhere('icon', 'like', 'm-%')
                    ->orWhere('icon', 'like', 'c-%'))
                ->update(['icon' => DB::raw("CONCAT('heroicon-', icon)")]);
        });
    }
};
