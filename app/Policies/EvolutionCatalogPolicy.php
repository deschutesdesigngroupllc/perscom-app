<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EvolutionCatalog;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class EvolutionCatalogPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('view_any_evolution_catalog');
    }

    public function view(AuthUser $authUser, EvolutionCatalog $evolutionCatalog): bool
    {
        return $authUser->can('view_evolution_catalog');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('create_evolution_catalog');
    }

    public function update(AuthUser $authUser, EvolutionCatalog $evolutionCatalog): bool
    {
        return $authUser->can('update_evolution_catalog');
    }

    public function delete(AuthUser $authUser, EvolutionCatalog $evolutionCatalog): bool
    {
        return $authUser->can('delete_evolution_catalog');
    }

    public function restore(AuthUser $authUser, EvolutionCatalog $evolutionCatalog): bool
    {
        return $authUser->can('restore_evolution_catalog');
    }

    public function forceDelete(AuthUser $authUser, EvolutionCatalog $evolutionCatalog): bool
    {
        return $authUser->can('force_delete_evolution_catalog');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('force_delete_any_evolution_catalog');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('restore_any_evolution_catalog');
    }

    public function replicate(AuthUser $authUser, EvolutionCatalog $evolutionCatalog): bool
    {
        return $authUser->can('replicate_evolution_catalog');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('reorder_evolution_catalog');
    }
}
