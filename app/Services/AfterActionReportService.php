<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Events\OccurrenceData;
use App\Exceptions\AfterActionReportException;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\RollState;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;
use ValueError;

use function in_array;

class AfterActionReportService
{
    /**
     * Start a draft report for a unit, or for the whole evolution.
     *
     * Pre-fills the objective from the evolution and the roll with the expected members.
     *
     * @throws AfterActionReportException when the evolution, the unit, or the author rules it out
     * @throws Throwable when the report cannot be saved
     */
    public static function start(User $author, Evolution $evolution, ?Unit $unit = null): AfterActionReport
    {
        static::ensureCanBeFiled($evolution, $unit);

        if (! static::canFile($author, $evolution, $unit)) {
            throw AfterActionReportException::cannotFile($unit);
        }

        return DB::transaction(function () use ($author, $evolution, $unit): AfterActionReport {
            Evolution::query()->whereKey($evolution->getKey())->lockForUpdate()->first();

            if (static::reportFor($evolution, $unit) instanceof AfterActionReport) {
                throw AfterActionReportException::alreadyFiled($unit);
            }

            $report = AfterActionReport::query()->create([
                'evolution_id' => $evolution->getKey(),
                'unit_id' => $unit?->getKey(),
                'author_id' => $author->getKey(),
                'objective' => $evolution->objective,
            ]);

            collect(static::expectedRoll($evolution, $unit))->each(
                fn (?RollState $state, int $userId): AfterActionReportRoll => $report->roll()->create([
                    'user_id' => $userId,
                    'state' => $state,
                ]),
            );

            return $report;
        });
    }

    /**
     * Save the sections and the roll of a draft.
     *
     * Members left off the roll are removed from it, unless they are expected at the evolution.
     *
     * @param  array<string, mixed>  $sections
     * @param  array<int, RollState|string|null>  $roll  the state of each member, keyed by member
     *
     * @throws AfterActionReportException when the report is no longer a draft
     * @throws ValueError when a roll state is not one of Present, Excused, or Absent
     * @throws Throwable when the report cannot be saved
     */
    public static function save(AfterActionReport $report, array $sections, array $roll): AfterActionReport
    {
        if (! $report->isDraft()) {
            throw AfterActionReportException::notADraft();
        }

        $states = collect($roll)->map(fn (RollState|string|null $state): ?RollState => static::state($state));

        return DB::transaction(function () use ($report, $sections, $states): AfterActionReport {
            $report->update(Arr::only($sections, AfterActionReport::SECTIONS));

            $report->roll()
                ->whereNotIn('user_id', [...$states->keys()->all(), ...static::expectedMemberIds($report)])
                ->get()
                ->each(fn (AfterActionReportRoll $entry): ?bool => $entry->delete());

            User::query()->whereKey($states->keys()->all())->pluck('id')->each(
                fn (int $userId): AfterActionReportRoll => $report->roll()->updateOrCreate(
                    ['user_id' => $userId],
                    ['state' => $states->get($userId)],
                ),
            );

            return $report->unsetRelation('roll');
        });
    }

    /**
     * Submit a draft, recording its roll as attendance at the event.
     *
     * Members marked Present receive the record the evolution produces.
     *
     * @throws AfterActionReportException when the report is not a draft or its roll is unfinished
     * @throws Throwable when the report cannot be saved
     */
    public static function submit(User $actor, AfterActionReport $report): AfterActionReport
    {
        if (! $report->isDraft()) {
            throw AfterActionReportException::notADraft();
        }

        $unmarked = $report->roll()->whereNull('state')->count();

        if ($unmarked > 0) {
            throw AfterActionReportException::rollIncomplete($unmarked);
        }

        return DB::transaction(function () use ($actor, $report): AfterActionReport {
            static::recordAttendance($report);

            $report->update([
                'status' => AfterActionReportStatus::SUBMITTED,
                'submitted_by_id' => $actor->getKey(),
                'submitted_at' => now(),
            ]);

            DerivedRecordService::syncForReport($report);

            return $report;
        });
    }

    /**
     * Determine whether the member may read the report.
     *
     * A draft is read by its author, the chain of its unit, and staff; once submitted, by its roll too.
     */
    public static function canRead(User $user, AfterActionReport $report): bool
    {
        if (ChainOfCommandService::isStaff($user) || (int) $report->author_id === (int) $user->getKey()) {
            return true;
        }

        if (static::leadsOrIsAbove($user, $report->evolution, $report->unit)) {
            return true;
        }

        return ! $report->isDraft() && $report->roll()->where('user_id', $user->getKey())->exists();
    }

    /**
     * Determine whether the member may file for the unit or the evolution.
     *
     * An evolution that names no unit answers to the member who scheduled it.
     */
    public static function canFile(User $user, ?Evolution $evolution, ?Unit $unit = null): bool
    {
        if (ChainOfCommandService::isStaff($user)) {
            return true;
        }

        if (! $evolution instanceof Evolution) {
            return false;
        }

        if (! $unit instanceof Unit && $evolution->units()->doesntExist()) {
            return (int) $evolution->author_id === (int) $user->getKey();
        }

        return static::leadsOrIsAbove($user, $evolution, $unit);
    }

    /**
     * Get the participating units the member may file a report for.
     *
     * Empty unless the evolution takes one report per unit.
     *
     * @return Collection<int, Unit>
     */
    public static function fileableUnits(User $user, Evolution $evolution): Collection
    {
        if ($evolution->report_mode !== EvolutionReportMode::PER_UNIT || $evolution->isCancelled()) {
            return new Collection;
        }

        return $evolution->units()
            ->orderBy('name')
            ->get()
            ->filter(fn (Unit $unit): bool => ChainOfCommandService::canActFor($user, $unit))
            ->values();
    }

    /**
     * Get the report filed for the unit, or the one for the whole evolution.
     */
    public static function reportFor(Evolution $evolution, ?Unit $unit = null): ?AfterActionReport
    {
        return AfterActionReport::query()
            ->where('evolution_id', $evolution->getKey())
            ->where('unit_id', $unit?->getKey())
            ->first();
    }

    /**
     * Get the roll a new report starts with, keyed by member.
     *
     * Members who checked in are Present; everyone else is left for the leader to mark.
     *
     * @return array<int, RollState|null>
     */
    public static function expectedRoll(Evolution $evolution, ?Unit $unit = null): array
    {
        $occurrence = EvolutionService::occurrenceFor($evolution);

        $registrations = $occurrence instanceof OccurrenceData
            ? EventAttendanceService::registrationsFor($occurrence)
            : collect();

        return EvolutionService::expectedMembers($evolution, $unit)
            ->mapWithKeys(function (User $member) use ($registrations): array {
                $registration = $registrations->get($member->getKey());

                $checkedIn = $registration instanceof EventRegistration
                    && $registration->status === EventRegistrationStatus::ATTENDED;

                return [(int) $member->getKey() => $checkedIn ? RollState::PRESENT : null];
            })
            ->all();
    }

    /**
     * Get the leaders who are told when the report is submitted.
     *
     * These are the next leaders up from the unit, or from each participating unit, without the
     * members who wrote and submitted the report.
     *
     * @return Collection<int, User>
     */
    public static function superiors(AfterActionReport $report): Collection
    {
        $unit = $report->unit;
        $units = $unit instanceof Unit ? new Collection([$unit]) : ($report->evolution?->units ?? new Collection);

        /** @var Collection<int, User> $superiors */
        $superiors = $units->isEmpty() ? ChainOfCommandService::staff() : new Collection;

        $units->each(function (Unit $unit) use (&$superiors): void {
            $superiors = $superiors->merge(ChainOfCommandService::superiors($unit));
        });

        $writers = [(int) $report->author_id, (int) $report->submitted_by_id];

        return $superiors
            ->unique(fn (User $user): mixed => $user->getKey())
            ->reject(fn (User $user): bool => in_array((int) $user->getKey(), $writers, true))
            ->values();
    }

    /**
     * Refuse a report the evolution does not take for the unit.
     *
     * @throws AfterActionReportException when the evolution or the unit rules a report out
     */
    protected static function ensureCanBeFiled(Evolution $evolution, ?Unit $unit): void
    {
        if (! $evolution->requiresReport()) {
            throw AfterActionReportException::noReportNeeded();
        }

        if ($evolution->isCancelled()) {
            throw AfterActionReportException::evolutionCancelled();
        }

        if ($evolution->report_mode === EvolutionReportMode::WHOLE_EVOLUTION) {
            if ($unit instanceof Unit) {
                throw AfterActionReportException::unitNotAllowed();
            }

            return;
        }

        if (! $unit instanceof Unit) {
            throw AfterActionReportException::unitRequired();
        }

        if ($evolution->units()->whereKey($unit->getKey())->doesntExist()) {
            throw AfterActionReportException::unitNotParticipating($unit);
        }
    }

    /**
     * Determine whether the member leads or sits above the unit.
     *
     * Without a unit, any unit named on the evolution counts.
     */
    protected static function leadsOrIsAbove(User $user, ?Evolution $evolution, ?Unit $unit): bool
    {
        $led = ChainOfCommandService::unitIdsFor($user);

        if (blank($led)) {
            return false;
        }

        if ($unit instanceof Unit) {
            return in_array((int) $unit->getKey(), $led, true);
        }

        return $evolution instanceof Evolution && $evolution->units()->whereIn('units.id', $led)->exists();
    }

    /**
     * Get the members expected on the report's roll.
     *
     * @return list<int>
     */
    protected static function expectedMemberIds(AfterActionReport $report): array
    {
        $evolution = $report->evolution;

        if (! $evolution instanceof Evolution) {
            return [];
        }

        return EvolutionService::expectedMembers($evolution, $report->unit)
            ->map(fn (User $member): int => (int) $member->getKey())
            ->values()
            ->all();
    }

    /**
     * Record the report's roll as attendance at its event.
     */
    protected static function recordAttendance(AfterActionReport $report): void
    {
        $evolution = $report->evolution;
        $event = $evolution?->event;
        $occurrence = $evolution instanceof Evolution ? EvolutionService::occurrenceFor($evolution) : null;

        if (! $event instanceof Event || ! $occurrence instanceof OccurrenceData) {
            return;
        }

        $roll = $report->roll()->get();

        $marked = fn (RollState $state): array => $roll
            ->filter(fn (AfterActionReportRoll $entry): bool => $entry->state === $state)
            ->map(fn (AfterActionReportRoll $entry): int => (int) $entry->user_id)
            ->values()
            ->all();

        EventAttendanceService::recordAttendance(
            $event,
            $marked(RollState::PRESENT),
            $marked(RollState::ABSENT),
            $occurrence,
            $marked(RollState::EXCUSED),
        );
    }

    /**
     * @throws ValueError when the state is not one of Present, Excused, or Absent
     */
    protected static function state(RollState|string|null $state): ?RollState
    {
        if ($state instanceof RollState || blank($state)) {
            return $state instanceof RollState ? $state : null;
        }

        return RollState::from($state);
    }
}
