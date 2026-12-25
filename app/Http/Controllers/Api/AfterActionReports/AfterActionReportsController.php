<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AfterActionReports;

use App\Exceptions\AfterActionReportException;
use App\Http\Controllers\Api\AuthorizesRequests;
use App\Http\Requests\Api\AfterActionReportRequest;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use App\Services\AfterActionReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class AfterActionReportsController extends Controller
{
    use AuthorizesRequests;

    protected $model = AfterActionReport::class;

    protected $request = AfterActionReportRequest::class;

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return [
            'amendments',
            'amendments.*',
            'author',
            'evolution',
            'evolution.*',
            'returnedBy',
            'reviewedBy',
            'roll',
            'roll.*',
            'submittedBy',
            'unit',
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
        return [...$this->columns(), 'roll.user_id', 'roll.state', 'evolution.event_id'];
    }

    /**
     * Submit the draft, recording its roll as attendance at the event.
     *
     * @throws AccessDeniedHttpException when the member may not submit the report
     * @throws AfterActionReportException when the report is not a draft or its roll is unfinished
     * @throws Throwable when the report cannot be saved
     */
    public function submit(AfterActionReportRequest $request, int|string ...$args): JsonResource
    {
        [$report, $requestedRelations] = $this->reportFor($request, $args);

        $actor = $this->actor();

        if (! $actor->can('submit', $report)) {
            throw new AccessDeniedHttpException('Only a leader of the unit or its chain can submit this report.');
        }

        AfterActionReportService::submit($actor, $report);

        return $this->entityResponse($report->fresh($requestedRelations) ?? $report);
    }

    /**
     * Mark the submitted report Reviewed, with an optional comment.
     *
     * @throws AccessDeniedHttpException when the member may not review the report
     * @throws AfterActionReportException when the report is not submitted
     */
    public function review(AfterActionReportRequest $request, int|string ...$args): JsonResource
    {
        [$report, $requestedRelations] = $this->reportFor($request, $args);

        $actor = $this->reviewer($report);

        AfterActionReportService::review($actor, $report, $request->string('comment')->toString());

        return $this->entityResponse($report->fresh($requestedRelations) ?? $report);
    }

    /**
     * Return the report to its author for correction, with the reason.
     *
     * @throws AccessDeniedHttpException when the member may not return the report
     * @throws AfterActionReportException when the report is neither submitted nor reviewed
     */
    public function returnForCorrection(AfterActionReportRequest $request, int|string ...$args): JsonResource
    {
        [$report, $requestedRelations] = $this->reportFor($request, $args);

        $actor = $this->reviewer($report);

        AfterActionReportService::returnForCorrection($actor, $report, $request->string('reason')->toString());

        return $this->entityResponse($report->fresh($requestedRelations) ?? $report);
    }

    /**
     * Limit every fetch to the reports the member of the token may read.
     *
     * A token that belongs to no member reads every report its scope allows.
     *
     * @param  array<int, string>  $requestedRelations
     * @return Builder<AfterActionReport>
     */
    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        /** @var Builder<AfterActionReport> $query */
        $query = parent::buildFetchQuery($request, $requestedRelations);

        $user = Auth::guard('api')->user();

        if (! $user instanceof User || $user->can('viewEvery', AfterActionReport::class)) {
            return $query;
        }

        return $query->readableBy($user);
    }

    /**
     * Start the draft through the shared domain rules.
     *
     * @throws AccessDeniedHttpException when the token does not belong to a member
     * @throws AfterActionReportException when the evolution, the unit, or the member rules it out
     * @throws Throwable when the report cannot be saved
     */
    protected function beforeStore(Request $request, Model $entity): JsonResponse
    {
        $report = AfterActionReportService::start(
            $this->actor(),
            Evolution::query()->findOrFail($request->integer('evolution_id')),
            Unit::query()->find($request->input('unit_id')),
        );

        $report = $this->saveFromRequest($request, $report);

        return $this->entityResponse($report)->response()->setStatusCode(201);
    }

    /**
     * Save the sections and the roll of a draft, or amend a submitted report.
     *
     * @throws AccessDeniedHttpException when the member may not change the report
     * @throws AfterActionReportException when the roll of a submitted report is left unmarked
     * @throws Throwable when the report cannot be saved
     */
    protected function beforeUpdate(Request $request, Model $entity): ?JsonResponse
    {
        if (! $entity instanceof AfterActionReport) {
            return null;
        }

        if (! $this->actor()->can($entity->isDraft() ? 'update' : 'amend', $entity)) {
            throw new AccessDeniedHttpException('Only a leader of the unit or its chain can change this report.');
        }

        return $this->entityResponse($this->saveFromRequest($request, $entity))->response();
    }

    /**
     * @throws AccessDeniedHttpException when the member may not delete the report
     */
    protected function beforeDestroy(Request $request, Model $entity): null
    {
        if ($entity instanceof AfterActionReport && ! $this->actor()->can('delete', $entity)) {
            throw new AccessDeniedHttpException('Only a leader of the unit or its chain can delete this draft.');
        }

        return null;
    }

    /**
     * Save what the request names, leaving the rest of the report as it is.
     *
     * A report that is no longer a draft is amended.
     *
     * @throws AccessDeniedHttpException when the token does not belong to a member
     * @throws AfterActionReportException when the roll of a submitted report is left unmarked
     * @throws Throwable when the report cannot be saved
     */
    protected function saveFromRequest(Request $request, AfterActionReport $report): AfterActionReport
    {
        $roll = $request->has('roll')
            ? collect($request->array('roll'))->mapWithKeys(fn (array $entry): array => [
                (int) $entry['user_id'] => $entry['state'] ?? null,
            ])
            : $report->roll()->get()->mapWithKeys(fn (AfterActionReportRoll $entry): array => [
                (int) $entry->user_id => $entry->state,
            ]);

        /** @var array<int, RollState|string|null> $states */
        $states = $roll->all();
        $sections = Arr::only($request->safe()->all(), AfterActionReport::SECTIONS);

        $report = $report->isDraft()
            ? AfterActionReportService::save($report, $sections, $states)
            : AfterActionReportService::amend($this->actor(), $report, $sections, $states);

        return $report->fresh($this->relationsResolver->requestedRelations($request)) ?? $report;
    }

    /**
     * Fetch the report the request names, with the relations it asks for.
     *
     * @param  array<int, int|string>  $args
     * @return array{0: AfterActionReport, 1: array<int, string>}
     */
    protected function reportFor(AfterActionReportRequest $request, array $args): array
    {
        $this->authorize('update', [AfterActionReport::class]);

        $requestedRelations = $this->relationsResolver->requestedRelations($request);

        /** @var AfterActionReport $report */
        $report = $this->runFetchQuery(
            $request,
            $this->buildFetchQuery($request, $requestedRelations),
            $this->keyResolver->resolveStandardOperationKey($request, $args),
        );

        return [$report, $requestedRelations];
    }

    /**
     * Get the member of the token, who must be allowed to review the report.
     *
     * @throws AccessDeniedHttpException when the member may not review or return the report
     */
    protected function reviewer(AfterActionReport $report): User
    {
        $actor = $this->actor();

        if (! AfterActionReportService::canReview($actor, $report)) {
            throw new AccessDeniedHttpException(
                'Only a leader above the unit that filed this report, or staff, can review or return it.',
            );
        }

        return $actor;
    }

    /**
     * Get the member the token belongs to, who writes the report.
     *
     * @throws AccessDeniedHttpException when the token does not belong to a member
     */
    protected function actor(): User
    {
        $user = Auth::guard('api')->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException('An After-Action Report needs an API key that belongs to a member.');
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
            'evolution_id',
            'unit_id',
            'author_id',
            'objective',
            'summary',
            'sustain',
            'improve',
            'status',
            'review_comment',
            'submitted_by_id',
            'submitted_at',
            'reviewed_by_id',
            'reviewed_at',
            'returned_by_id',
            'returned_at',
            'created_at',
            'updated_at',
        ];
    }
}
