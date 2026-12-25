<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Evolution;
use App\Models\User;
use App\Services\ChainOfCommandService;
use App\Services\EvolutionService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class EvolutionPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the member may open the list of evolutions.
     *
     * The list itself only holds the evolutions the member may view.
     */
    public function viewAny(AuthUser $authUser): bool
    {
        if ($this->viewEvery($authUser)) {
            return true;
        }

        return $authUser instanceof User
            && (filled($authUser->unit_id) || ChainOfCommandService::isLeader($authUser));
    }

    /**
     * Determine whether the member may view every evolution.
     */
    public function viewEvery(AuthUser $authUser): bool
    {
        return $authUser->can('view_any_evolution')
            || $authUser->can('view_evolution')
            || $this->isStaff($authUser);
    }

    public function view(AuthUser $authUser, ?Evolution $evolution = null): bool
    {
        if (! $evolution instanceof Evolution) {
            return $this->viewAny($authUser);
        }

        return $this->viewEvery($authUser)
            || ($authUser instanceof User && EvolutionService::involves($evolution, $authUser));
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('create_evolution')
            || $this->isStaff($authUser)
            || ($authUser instanceof User && ChainOfCommandService::isLeader($authUser));
    }

    public function update(AuthUser $authUser, Evolution $evolution): bool
    {
        return $authUser->can('update_evolution') || $this->canActFor($authUser, $evolution);
    }

    public function delete(AuthUser $authUser, Evolution $evolution): bool
    {
        return $authUser->can('delete_evolution') || $this->canActFor($authUser, $evolution);
    }

    public function restore(AuthUser $authUser, Evolution $evolution): bool
    {
        return $authUser->can('restore_evolution');
    }

    public function forceDelete(AuthUser $authUser, Evolution $evolution): bool
    {
        return $authUser->can('force_delete_evolution');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('force_delete_any_evolution');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('restore_any_evolution');
    }

    public function replicate(AuthUser $authUser, Evolution $evolution): bool
    {
        return $authUser->can('replicate_evolution');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('reorder_evolution');
    }

    protected function isStaff(AuthUser $authUser): bool
    {
        return $authUser instanceof User && ChainOfCommandService::isStaff($authUser);
    }

    protected function canActFor(AuthUser $authUser, Evolution $evolution): bool
    {
        return $authUser instanceof User
            && (ChainOfCommandService::isStaff($authUser) || EvolutionService::canActFor($evolution, $authUser));
    }
}
