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
    protected array $permissions = [
        'manage_operations',
        'view_any_evolution_catalog',
        'view_evolution_catalog',
        'create_evolution_catalog',
        'update_evolution_catalog',
        'delete_evolution_catalog',
        'restore_evolution_catalog',
        'force_delete_evolution_catalog',
        'force_delete_any_evolution_catalog',
        'restore_any_evolution_catalog',
        'replicate_evolution_catalog',
        'reorder_evolution_catalog',
        'view_any_evolution',
        'view_evolution',
        'create_evolution',
        'update_evolution',
        'delete_evolution',
        'restore_evolution',
        'force_delete_evolution',
        'force_delete_any_evolution',
        'restore_any_evolution',
        'replicate_evolution',
        'reorder_evolution',
        'view_any_after_action_report',
        'view_after_action_report',
        'create_after_action_report',
        'update_after_action_report',
        'delete_after_action_report',
        'restore_after_action_report',
        'force_delete_after_action_report',
        'force_delete_any_after_action_report',
        'restore_any_after_action_report',
        'replicate_after_action_report',
        'reorder_after_action_report',
    ];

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
