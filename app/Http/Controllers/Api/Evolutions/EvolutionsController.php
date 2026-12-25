<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Evolutions;

use App\Exceptions\EvolutionAuthorityException;
use App\Http\Controllers\Api\AuthorizesRequests;
use App\Http\Requests\Api\EvolutionRequest;
use App\Models\Evolution;
use App\Models\User;
use App\Services\EvolutionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class EvolutionsController extends Controller
{
    use AuthorizesRequests;

    protected $model = Evolution::class;

    protected $request = EvolutionRequest::class;

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return [
            'author',
            'catalogEntry',
            'catalogEntry.*',
            'event',
            'event.*',
            'units',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return $this->columns();
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return $this->columns();
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return [...$this->columns(), 'units.id', 'event.calendar_id'];
    }

    /**
     * Schedule the evolution and its event through the shared domain rules.
     *
     * @throws AccessDeniedHttpException when the token does not belong to a member
     * @throws EvolutionAuthorityException when the member may not act for a named unit
     * @throws Throwable when the evolution cannot be saved
     */
    protected function beforeStore(Request $request, Model $entity): JsonResponse
    {
        $attributes = $request->safe()->all();

        $evolution = EvolutionService::schedule($this->actor(), [
            ...Arr::except($attributes, ['starts', 'ends']),
            'starts' => Date::parse($attributes['starts']),
            'ends' => filled($attributes['ends'] ?? null) ? Date::parse($attributes['ends']) : null,
        ]);

        $evolution = $evolution->fresh($this->relationsResolver->requestedRelations($request)) ?? $evolution;

        return $this->entityResponse($evolution)->response()->setStatusCode(201);
    }

    /**
     * Replace the participating units when the request names them.
     *
     * @throws AccessDeniedHttpException when the token does not belong to a member
     * @throws EvolutionAuthorityException when the member may not act for a named unit
     */
    protected function beforeUpdate(Request $request, Model $entity): null
    {
        if ($entity instanceof Evolution && $request->has('units')) {
            EvolutionService::syncUnits($this->actor(), $entity, $request->array('units'));
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function performFill(Request $request, Model $entity, array $attributes): void
    {
        parent::performFill($request, $entity, Arr::except($attributes, ['units']));
    }

    /**
     * Get the member the token belongs to, who acts for the evolution.
     *
     * @throws AccessDeniedHttpException when the token does not belong to a member
     */
    protected function actor(): User
    {
        $user = Auth::guard('api')->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException('Scheduling an evolution needs an API key that belongs to a member.');
        }

        return $user;
    }

    /**
     * @return array<int, string>
     */
    protected function columns(): array
    {
        return [
            'id',
            'event_id',
            'event_occurrence_id',
            'evolution_catalog_id',
            'author_id',
            'objective',
            'report_mode',
            'record_type',
            'record_text',
            'created_at',
            'updated_at',
        ];
    }
}
