<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Enums\AssignmentRecordType;
use App\Models\Unit;
use App\Models\UnitSlot;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Models\Permission;

use function in_array;

class ChainOfCommandService
{
    /**
     * The permission that lets a member act for any unit without leading it.
     */
    public const string STAFF_PERMISSION = 'manage_operations';

    /**
     * Get the members who hold a leadership position in the unit.
     *
     * A member holds one through their assignment, their roster slot, or a secondary assignment.
     *
     * @return Collection<int, User>
     */
    public static function leaders(Unit $unit): Collection
    {
        return static::leadersOf([(int) $unit->getKey()]);
    }

    /**
     * Get the unit's leaders followed by the leaders of each parent unit.
     *
     * @return Collection<int, User>
     */
    public static function chain(Unit $unit): Collection
    {
        /** @var Collection<int, User> $chain */
        $chain = new Collection;

        static::lineage($unit)->each(function (Unit $link) use (&$chain): void {
            $chain = $chain->merge(static::leaders($link));
        });

        return $chain->unique(fn (User $user): mixed => $user->getKey())->values();
    }

    /**
     * Get the leaders of the nearest parent unit that has any.
     *
     * Falls back to staff when no parent unit has a leader.
     *
     * @return Collection<int, User>
     */
    public static function superiors(Unit $unit): Collection
    {
        return static::firstLed(static::lineage($unit)->skip(1));
    }

    /**
     * Get who answers for the unit: its leaders, else the nearest parent's.
     *
     * Falls back to staff when no unit in the lineage has a leader.
     *
     * @return Collection<int, User>
     */
    public static function responsible(Unit $unit): Collection
    {
        return static::firstLed(static::lineage($unit));
    }

    /**
     * Get the members who may act for any unit.
     *
     * @return Collection<int, User>
     */
    public static function staff(): Collection
    {
        if (Permission::query()->where('name', static::STAFF_PERMISSION)->doesntExist()) {
            return new Collection;
        }

        return User::permission(static::STAFF_PERMISSION)->orderBy('id')->get();
    }

    /**
     * Get the units a member leads, with every sub-unit beneath them.
     *
     * @return list<int>
     */
    public static function unitIdsFor(User $user): array
    {
        $led = static::ledUnitIds($user);

        return Unit::query()
            ->withoutGlobalScopes()
            ->whereIn('id', $led)
            ->get()
            ->flatMap(fn (Unit $unit): array => [(int) $unit->getKey(), ...$unit->descendantIds()])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Determine whether the member leads the unit or a unit above it.
     */
    public static function leadsOrIsAbove(User $user, Unit $unit): bool
    {
        return in_array((int) $unit->getKey(), static::unitIdsFor($user), true);
    }

    /**
     * Determine whether the member may act for the unit, as a leader or as staff.
     */
    public static function canActFor(User $user, Unit $unit): bool
    {
        return static::isStaff($user) || static::leadsOrIsAbove($user, $unit);
    }

    /**
     * Determine whether the member holds the staff permission.
     */
    public static function isStaff(User $user): bool
    {
        return $user->can(static::STAFF_PERMISSION);
    }

    /**
     * Determine whether the member leads any unit.
     */
    public static function isLeader(User $user): bool
    {
        return filled(static::ledUnitIds($user));
    }

    /**
     * Get the unit followed by each of its parents, nearest first.
     *
     * @return Collection<int, Unit>
     */
    protected static function lineage(Unit $unit): Collection
    {
        $lineage = new Collection([$unit]);
        $seen = [(int) $unit->getKey()];
        $parentId = $unit->parent_id;

        while (filled($parentId) && ! in_array((int) $parentId, $seen, true)) {
            $parent = Unit::query()->withoutGlobalScopes()->find($parentId);

            if (! $parent instanceof Unit) {
                break;
            }

            $lineage->push($parent);
            $seen[] = (int) $parent->getKey();
            $parentId = $parent->parent_id;
        }

        return $lineage;
    }

    /**
     * Get the leaders of the first unit that has any, else staff.
     *
     * @param  iterable<int, Unit>  $units
     * @return Collection<int, User>
     */
    protected static function firstLed(iterable $units): Collection
    {
        foreach ($units as $unit) {
            $leaders = static::leaders($unit);

            if ($leaders->isNotEmpty()) {
                return $leaders;
            }
        }

        return static::staff();
    }

    /**
     * Get the units in which the member holds a leadership position.
     *
     * @return list<int>
     */
    protected static function ledUnitIds(User $user): array
    {
        $primary = filled($user->unit_id) && $user->position?->leadership
            ? [(int) $user->unit_id]
            : [];

        $slot = $user->unit_slot;
        $slotted = $slot instanceof UnitSlot && $slot->slot?->position?->leadership
            ? [(int) $slot->unit_id]
            : [];

        $secondary = $user->secondary_assignment_records()
            ->whereNotNull('unit_id')
            ->whereHas('position', fn (Builder $query): Builder => $query->where('leadership', true))
            ->pluck('unit_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_unique([...$primary, ...$slotted, ...$secondary]));
    }

    /**
     * Get the members holding a leadership position in any of the units.
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, User>
     */
    protected static function leadersOf(array $unitIds): Collection
    {
        return User::query()
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $query): Builder => $query
                    ->whereIn('unit_id', $unitIds)
                    ->whereHas('position', fn (Builder $query): Builder => $query->where('leadership', true)))
                ->orWhereHas('unit_slot', fn (Builder $query): Builder => $query
                    ->whereIn('unit_id', $unitIds)
                    ->whereHas('slot.position', fn (Builder $query): Builder => $query->where('leadership', true)))
                ->orWhereHas('assignment_records', fn (Builder $query): Builder => $query
                    ->where('type', AssignmentRecordType::SECONDARY)
                    ->whereIn('unit_id', $unitIds)
                    ->whereHas('position', fn (Builder $query): Builder => $query->where('leadership', true))))
            ->orderBy('id')
            ->get();
    }
}
