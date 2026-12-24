<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Data\Events\OccurrenceData;
use App\Exceptions\EventRegistrationException;
use App\Http\Controllers\Api\AuthorizesRequests;
use App\Http\Requests\Api\EventRegistrationRequest;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use App\Services\EventOccurrenceService;
use App\Services\EventRegistrationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Date;
use Orion\Http\Controllers\RelationController;
use Orion\Http\Requests\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EventsRegistrationsController extends RelationController
{
    use AuthorizesRequests;

    protected $model = Event::class;

    protected $request = EventRegistrationRequest::class;

    protected $relation = 'eventRegistrations';

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return [
            'event',
            'event.*',
            'occurrence',
            'user',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return [
            'id',
            'user_id',
            'user.id',
            'user.name',
            'event_id',
            'event_occurrence_id',
            'status',
            'checked_in_at',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return [
            'id',
            'user_id',
            'event_id',
            'event_occurrence_id',
            'status',
            'checked_in_at',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return [
            'id',
            'user_id',
            'user.id',
            'user.name',
            'event_id',
            'event_occurrence_id',
            'status',
            'checked_in_at',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildIndexFetchQuery(Request $request, Model $parentEntity, array $requestedRelations): Relation
    {
        $query = parent::buildIndexFetchQuery($request, $parentEntity, $requestedRelations);

        /** @var Event $parentEntity */
        if (filled($request->input('occurrence'))) {
            $occurrence = $this->occurrenceFromRequest($request, $parentEntity);

            if ($occurrence instanceof OccurrenceData) {
                $this->constrainToOccurrence($query, $occurrence);
            }
        }

        return $query;
    }

    /**
     * @throws EventRegistrationException
     * @throws NotFoundHttpException when the member or occurrence cannot be resolved
     */
    protected function beforeStore(Request $request, Model $parentEntity, Model $entity): JsonResponse
    {
        /** @var Event $parentEntity */
        $registration = $this->respondFromRequest($request, $parentEntity);

        return $this->registrationResponse($request, $registration, 201);
    }

    /**
     * @throws EventRegistrationException
     * @throws NotFoundHttpException when the member or occurrence cannot be resolved
     */
    protected function beforeUpdate(Request $request, Model $parentEntity, Model $entity): JsonResponse
    {
        /** @var Event $parentEntity */
        if (! $entity instanceof EventRegistration) {
            throw new NotFoundHttpException('The requested resource or endpoint could not be found.');
        }

        $registration = $this->respondFromRequest($request, $parentEntity, $entity);

        return $this->registrationResponse($request, $registration);
    }

    /**
     * @throws EventRegistrationException
     */
    protected function beforeDestroy(Request $request, Model $parentEntity, Model $entity): JsonResponse
    {
        if (! $entity instanceof EventRegistration) {
            throw new NotFoundHttpException('The requested resource or endpoint could not be found.');
        }

        EventRegistrationService::withdraw($entity);

        return $this->registrationResponse($request, $entity);
    }

    /**
     * Record the RSVP through the shared domain rules.
     *
     * @throws EventRegistrationException
     * @throws NotFoundHttpException when the member or occurrence cannot be resolved
     */
    protected function respondFromRequest(
        Request $request,
        Event $event,
        ?EventRegistration $registration = null,
    ): EventRegistration {
        $userId = $registration instanceof EventRegistration
            ? $registration->user_id
            : $request->integer('user_id');

        $user = User::query()->find($userId);

        if (! $user instanceof User) {
            throw new NotFoundHttpException('The requested resource or endpoint could not be found.');
        }

        $status = EventRegistrationStatus::from((string) $request->input('status'));
        $occurrence = $this->occurrenceFromRequest($request, $event, $registration);

        if (! $occurrence instanceof OccurrenceData) {
            throw new NotFoundHttpException('The requested resource or endpoint could not be found.');
        }

        return EventRegistrationService::respond(
            $occurrence,
            $user,
            $status,
            $this->wholeSeriesFromRequest($request, $event, $registration),
        );
    }

    /**
     * Resolve whether the RSVP applies to the whole series.
     */
    protected function wholeSeriesFromRequest(
        Request $request,
        Event $event,
        ?EventRegistration $registration,
    ): bool {
        if ($request->exists('whole_series')) {
            return $request->boolean('whole_series');
        }

        return $registration instanceof EventRegistration
            && $event->repeats
            && blank($registration->event_occurrence_id);
    }

    /**
     * Resolve the occurrence named on the request.
     *
     * @throws NotFoundHttpException when a named occurrence cannot be found
     */
    protected function occurrenceFromRequest(
        Request $request,
        Event $event,
        ?EventRegistration $registration = null,
    ): ?OccurrenceData {
        $value = $request->input('occurrence');

        if (filled($value)) {
            $starts = is_numeric($value)
                ? Date::createFromTimestamp((int) $value, config('app.timezone'))
                : Date::parse((string) $value);

            $occurrence = EventOccurrenceService::find($event, $starts);

            if (! $occurrence instanceof OccurrenceData) {
                throw new NotFoundHttpException('The requested resource or endpoint could not be found.');
            }

            return $occurrence;
        }

        if ($registration instanceof EventRegistration && filled($registration->event_occurrence_id)) {
            $registration->loadMissing('occurrence');

            $occurrence = EventOccurrenceService::find($event, $registration->occurrence->starts);

            if (! $occurrence instanceof OccurrenceData) {
                throw new NotFoundHttpException('The requested resource or endpoint could not be found.');
            }

            return $occurrence;
        }

        return EventOccurrenceService::currentOrNext($event);
    }

    /**
     * Keep series-wide RSVPs that still apply for this date.
     */
    protected function constrainToOccurrence(Relation $query, OccurrenceData $occurrence): void
    {
        $occurrenceId = $occurrence->event->repeats ? $occurrence->occurrence?->getKey() : null;

        $query->where(function (Builder $query) use ($occurrence, $occurrenceId): void {
            if (blank($occurrenceId)) {
                $query->whereNull('event_occurrence_id');

                return;
            }

            $query->where('event_occurrence_id', $occurrenceId)
                ->orWhere(function (Builder $query) use ($occurrence, $occurrenceId): void {
                    $query->whereNull('event_occurrence_id')
                        ->whereNotIn('user_id', EventRegistration::query()
                            ->select('user_id')
                            ->where('event_id', $occurrence->event->getKey())
                            ->where('event_occurrence_id', $occurrenceId));
                });
        });
    }

    protected function registrationResponse(
        Request $request,
        EventRegistration $registration,
        int $status = 200,
    ): JsonResponse {
        $registration->load($this->relationsResolver->requestedRelations($request));

        return $this->entityResponse($registration)->response()->setStatusCode($status);
    }
}
