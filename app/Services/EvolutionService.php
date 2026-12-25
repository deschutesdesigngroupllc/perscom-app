<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Evolutions\ScheduleEvolutionData;
use App\Exceptions\EvolutionAuthorityException;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\NotificationChannel;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Tenant\EvolutionScheduled;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Throwable;

use function in_array;

class EvolutionService
{
    /**
     * How long an evolution runs when no end or catalog duration is given.
     */
    public const int DEFAULT_DURATION_MINUTES = 60;

    /**
     * Schedule an evolution and the event it decorates.
     *
     * Tells the expected members once the evolution is saved.
     *
     * @param  array<string, mixed>|ScheduleEvolutionData  $attributes
     *
     * @throws EvolutionAuthorityException when the actor may not act for a named unit
     * @throws InvalidArgumentException when neither a name nor a catalog entry is given
     * @throws Throwable when the evolution cannot be saved
     */
    public static function schedule(User $actor, array|ScheduleEvolutionData $attributes): Evolution
    {
        $data = $attributes instanceof ScheduleEvolutionData
            ? $attributes
            : ScheduleEvolutionData::from($attributes);

        $unitIds = static::unitIdsWithinAuthority($actor, $data->units);

        $entry = filled($data->evolutionCatalogId)
            ? EvolutionCatalog::query()->find($data->evolutionCatalogId)
            : null;

        $name = $data->name ?? $entry?->name;

        if (blank($name)) {
            throw new InvalidArgumentException('An evolution needs a name or a catalog entry to take one from.');
        }

        $evolution = DB::transaction(function () use ($actor, $data, $entry, $name, $unitIds): Evolution {
            $event = Event::query()->create([
                'name' => $name,
                'calendar_id' => $data->calendarId,
                'description' => $data->description ?? $entry?->description,
                'location' => $data->location,
                'author_id' => $actor->getKey(),
                'all_day' => false,
                'starts' => $data->starts,
                'ends' => $data->ends ?? static::defaultEnd($data->starts, $entry),
                'repeats' => false,
                'registration_enabled' => $data->registrationEnabled,
            ]);

            $evolution = Evolution::query()->create([
                'event_id' => $event->getKey(),
                'evolution_catalog_id' => $entry?->getKey(),
                'author_id' => $actor->getKey(),
                'objective' => $data->objective ?? $entry?->objective,
                'report_mode' => $data->reportMode,
                'record_type' => $data->recordType ?? $entry->record_type ?? EvolutionRecordType::NONE,
                'record_text' => $data->recordText ?? $entry?->record_text,
            ]);

            $evolution->units()->sync($unitIds);

            return $evolution;
        });

        static::announce($actor, $evolution, $data->announcementChannels);

        return $evolution;
    }

    /**
     * Replace the units named on the evolution.
     *
     * @param  array<int, int|string>  $unitIds
     *
     * @throws EvolutionAuthorityException when the actor may not act for a named unit
     */
    public static function syncUnits(User $actor, Evolution $evolution, array $unitIds): void
    {
        $evolution->units()->sync(static::unitIdsWithinAuthority($actor, $unitIds));
        $evolution->unsetRelation('units');
    }

    /**
     * Get the units named on the evolution, with every sub-unit beneath them.
     *
     * @return list<int>
     */
    public static function participatingUnitIds(Evolution $evolution): array
    {
        return $evolution->units()
            ->get()
            ->flatMap(fn (Unit $unit): array => [(int) $unit->getKey(), ...$unit->descendantIds()])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Get the members expected at the evolution.
     *
     * Limited to one participating unit and its sub-units when a unit is given.
     *
     * @return Collection<int, User>
     */
    public static function expectedMembers(Evolution $evolution, ?Unit $unit = null): Collection
    {
        $unitIds = static::participatingUnitIds($evolution);

        if ($unit instanceof Unit) {
            $unitIds = array_values(array_intersect($unitIds, [(int) $unit->getKey(), ...$unit->descendantIds()]));
        }

        if (blank($unitIds)) {
            return new Collection;
        }

        return User::query()->whereIn('unit_id', $unitIds)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * Determine whether a business record decorates the event.
     */
    public static function isDecorated(Event $event): bool
    {
        if ($event->relationLoaded('evolution')) {
            return $event->evolution instanceof Evolution;
        }

        return $event->evolution()->exists();
    }

    /**
     * Determine whether an After-Action Report takes the event's roll.
     *
     * An evolution that needs no report leaves attendance to the event itself.
     */
    public static function takesTheRoll(Event $event): bool
    {
        $evolution = $event->evolution;

        return $evolution instanceof Evolution && $evolution->requiresReport();
    }

    /**
     * Get the units whose evolutions involve the member.
     *
     * These are the member's unit, the units they lead with their sub-units, and every unit above.
     *
     * @return list<int>
     */
    public static function involvedUnitIds(User $user): array
    {
        $own = filled($user->unit_id) ? [(int) $user->unit_id] : [];
        $unitIds = array_values(array_unique([...$own, ...ChainOfCommandService::unitIdsFor($user)]));

        return array_values(array_unique([...$unitIds, ...static::ancestorIds($unitIds)]));
    }

    /**
     * Determine whether the member is in, leads, or is above a unit taking part.
     */
    public static function involves(Evolution $evolution, User $user): bool
    {
        $involved = static::involvedUnitIds($user);

        return filled($involved) && $evolution->units()->whereIn('units.id', $involved)->exists();
    }

    /**
     * Determine whether the member may act for every named unit.
     *
     * An evolution that names no unit answers only to the member who scheduled it.
     */
    public static function canActFor(Evolution $evolution, User $user): bool
    {
        $units = $evolution->units()->get();

        if ($units->isEmpty()) {
            return (int) $evolution->author_id === (int) $user->getKey();
        }

        return $units->every(fn (Unit $unit): bool => ChainOfCommandService::canActFor($user, $unit));
    }

    /**
     * Resolve the named units, refusing any the actor may not act for.
     *
     * @param  array<int, int|string>  $unitIds
     * @return list<int>
     *
     * @throws EvolutionAuthorityException when the actor may not act for a named unit
     */
    protected static function unitIdsWithinAuthority(User $actor, array $unitIds): array
    {
        if (blank($unitIds)) {
            return [];
        }

        $units = Unit::query()->withoutGlobalScopes()->whereIn('id', $unitIds)->get();

        if (! ChainOfCommandService::isStaff($actor)) {
            $authority = ChainOfCommandService::unitIdsFor($actor);

            $refused = $units->first(fn (Unit $unit): bool => ! in_array((int) $unit->getKey(), $authority, true));

            if ($refused instanceof Unit) {
                throw EvolutionAuthorityException::cannotActFor($refused);
            }
        }

        return $units->map(fn (Unit $unit): int => (int) $unit->getKey())->values()->all();
    }

    /**
     * Get every unit above the given units.
     *
     * @param  list<int>  $unitIds
     * @return list<int>
     */
    protected static function ancestorIds(array $unitIds): array
    {
        $ancestors = [];
        $frontier = $unitIds;

        while (filled($frontier)) {
            $frontier = Unit::query()
                ->withoutGlobalScopes()
                ->whereIn('id', $frontier)
                ->whereNotNull('parent_id')
                ->pluck('parent_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->reject(fn (int $id): bool => in_array($id, $ancestors, true))
                ->values()
                ->all();

            $ancestors = [...$ancestors, ...$frontier];
        }

        return $ancestors;
    }

    /**
     * Get when the evolution ends when no end was given.
     */
    protected static function defaultEnd(CarbonInterface $starts, ?EvolutionCatalog $entry): CarbonInterface
    {
        return $starts->copy()->addMinutes($entry->default_duration_minutes ?? static::DEFAULT_DURATION_MINUTES);
    }

    /**
     * Tell the expected members and the chosen channels about the evolution.
     *
     * @param  array<int, NotificationChannel|string>  $channels
     */
    protected static function announce(User $actor, Evolution $evolution, array $channels): void
    {
        $members = static::expectedMembers($evolution);

        if ($members->isNotEmpty()) {
            Notification::send($members, new EvolutionScheduled($evolution));
        }

        NotificationChannel::organizationWide($channels)
            ->filter(fn (NotificationChannel $channel): bool => $channel->getEnabled())
            ->each(fn (NotificationChannel $channel): null => Notification::sendNow(
                $actor,
                new EvolutionScheduled($evolution),
                [$channel->getChannel()],
            ));
    }
}
