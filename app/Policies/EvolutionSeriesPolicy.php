<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EvolutionSeries;
use App\Models\User;
use App\Services\ChainOfCommandService;
use App\Services\EvolutionService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class EvolutionSeriesPolicy
{
    use HandlesAuthorization;

    public function update(AuthUser $authUser, EvolutionSeries $series): bool
    {
        return $authUser->can('update_evolution') || $this->canActFor($authUser, $series);
    }

    public function delete(AuthUser $authUser, EvolutionSeries $series): bool
    {
        return $authUser->can('delete_evolution') || $this->canActFor($authUser, $series);
    }

    protected function canActFor(AuthUser $authUser, EvolutionSeries $series): bool
    {
        return $authUser instanceof User
            && (ChainOfCommandService::isStaff($authUser) || EvolutionService::canActFor($series, $authUser));
    }
}
