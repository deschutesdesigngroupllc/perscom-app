<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EvolutionCatalog;

use App\Http\Controllers\Api\AuthorizesRequests;
use App\Http\Requests\Api\CompetencyRequest;
use App\Models\EvolutionCatalog;
use Orion\Http\Controllers\RelationController;

class EvolutionCatalogCompetenciesController extends RelationController
{
    use AuthorizesRequests;

    protected $model = EvolutionCatalog::class;

    protected $request = CompetencyRequest::class;

    protected $relation = 'competencies';
}
