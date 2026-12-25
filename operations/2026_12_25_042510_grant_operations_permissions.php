<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\PermissionRegistrar;
use TimoKoerber\LaravelOneTimeOperations\OneTimeOperation;

/**
 * Grant administrators the permissions for operations and After-Action Reports.
 */
return new class extends OneTimeOperation
{
    /**
     * @var array<int, string>
     */
    protected array $permissions = ['manage_operations'];

    public function process(): void
    {
        tenancy()->runForMultiple(Tenant::all(), function (Tenant $tenant): void {
            $role = Role::query()->where('name', 'Admin')->where('guard_name', 'web')->first();

            if (! $role instanceof Role) {
                return;
            }

            $role->givePermissionTo(collect($this->permissions)
                ->map(fn (string $name): PermissionContract => Permission::findOrCreate($name, 'web'))
                ->all());

            resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        });
    }
};
