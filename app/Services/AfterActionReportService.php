<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Events\OccurrenceData;
use App\Events\AfterActionReportAmended;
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
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

            static::writeRoll($report, $states);

            return $report->unsetRelation('roll');
        });
    }

    /**
     * Submit a draft, recording its roll as attendance at the event.
     *
     * Members marked Present receive the record the evolution produces, and absences are followed up.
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

        $report = DB::transaction(function () use ($actor, $report): AfterActionReport {
            static::recordAttendance($report);

            $report->update([
                'status' => AfterActionReportStatus::SUBMITTED,
                'submitted_by_id' => $actor->getKey(),
                'submitted_at' => now(),
            ]);

            DerivedRecordService::syncForReport($report);

            return $report;
        });

        AbsenceFollowUpService::followUp($report);

        return $report;
    }

    /**
     * Mark a submitted report Reviewed, with an optional comment.
     *
     * @throws AfterActionReportException when the report is not submitted or the member may not review it
     */
    public static function review(
        User $reviewer,
        AfterActionReport $report,
        ?string $comment = null,
    ): AfterActionReport {
        if ($report->status !== AfterActionReportStatus::SUBMITTED) {
            throw AfterActionReportException::notAwaitingReview();
        }

        if (! static::canReview($reviewer, $report)) {
            throw AfterActionReportException::cannotReview();
        }

        $report->update([
            'status' => AfterActionReportStatus::REVIEWED,
            'review_comment' => filled($comment) ? Str::trim($comment) : null,
            'reviewed_by_id' => $reviewer->getKey(),
            'reviewed_at' => now(),
        ]);

        return $report;
    }

    /**
     * Return a submitted or reviewed report to its author for correction.
     *
     * The attendance and records the report committed when it was submitted are kept.
     *
     * @throws AfterActionReportException when the report, the member, or a missing reason rules it out
     */
    public static function returnForCorrection(
        User $reviewer,
        AfterActionReport $report,
        string $reason,
    ): AfterActionReport {
        if (! $report->canBeReturned()) {
            throw AfterActionReportException::cannotBeReturned();
        }

        if (! static::canReview($reviewer, $report)) {
            throw AfterActionReportException::cannotReview();
        }

        if (blank(Str::trim($reason))) {
            throw AfterActionReportException::reasonRequired();
        }

        $report->update([
            'status' => AfterActionReportStatus::RETURNED,
            'review_comment' => Str::trim($reason),
            'returned_by_id' => $reviewer->getKey(),
            'returned_at' => now(),
        ]);

        return $report;
    }

    /**
     * Change the sections and the roll of a report after it was submitted.
     *
     * Attendance, the records the evolution produces, and absence follow-up track the roll, and a
     * returned report is submitted again.
     *
     * @param  array<string, mixed>  $sections
     * @param  array<int, RollState|string|null>  $roll  the state of each member, keyed by member
     *
     * @throws AfterActionReportException when the report, the member, or an unmarked member rules it out
     * @throws ValueError when a roll state is not one of Present, Excused, or Absent
     * @throws Throwable when the report cannot be saved
     */
    public static function amend(
        User $actor,
        AfterActionReport $report,
        array $sections,
        array $roll,
    ): AfterActionReport {
        if ($report->isDraft()) {
            throw AfterActionReportException::notSubmitted();
        }

        if (! static::canAmend($actor, $report)) {
            throw AfterActionReportException::cannotAmend();
        }

        $states = collect($roll)->map(fn (RollState|string|null $state): ?RollState => static::state($state));
        $unmarked = $states->filter(fn (?RollState $state): bool => ! $state instanceof RollState)->count();

        if ($unmarked > 0) {
            throw AfterActionReportException::rollIncomplete($unmarked, 'saving');
        }

        $before = static::rollStates($report);

        $report = DB::transaction(function () use ($actor, $report, $sections, $states, $before): AfterActionReport {
            $report->fill(Arr::only($sections, AfterActionReport::SECTIONS));
            $changedSections = array_values(
                array_intersect(AfterActionReport::SECTIONS, array_keys($report->getDirty())),
            );

            static::writeRoll($report, $states);
            static::recordAttendance($report);

            if ($report->status === AfterActionReportStatus::RETURNED) {
                $report->fill([
                    'status' => AfterActionReportStatus::SUBMITTED,
                    'submitted_by_id' => $actor->getKey(),
                    'submitted_at' => now(),
                ]);
            }

            $report->save();

            $after = static::rollStates($report);
            static::syncRecords($report, $before->keys()->diff($after->keys())->all());

            $rollChanges = static::rollChanges($before, $after);

            if (filled($changedSections) || filled($rollChanges)) {
                $amendment = $report->amendments()->create([
                    'user_id' => $actor->getKey(),
                    'changeset' => ['sections' => $changedSections, 'roll' => $rollChanges],
                ]);

                event(new AfterActionReportAmended($report, $amendment));
            }

            return $report->unsetRelation('roll')->unsetRelation('amendments');
        });

        AbsenceFollowUpService::followUp($report, $before);

        return $report;
    }

    /**
     * Determine whether the member may review the report or return it.
     *
     * That is staff, or a leader above the unit that filed it, and never the member who wrote or
     * submitted it. A report for the whole evolution is reviewed from above any participating unit.
     */
    public static function canReview(User $user, AfterActionReport $report): bool
    {
        if (in_array((int) $user->getKey(), [(int) $report->author_id, (int) $report->submitted_by_id], true)) {
            return false;
        }

        if (ChainOfCommandService::isStaff($user)) {
            return true;
        }

        $led = ChainOfCommandService::unitIdsFor($user);
        $unit = $report->unit;
        $units = $unit instanceof Unit ? new Collection([$unit]) : ($report->evolution?->units ?? new Collection);

        return filled($led) && $units->contains(
            fn (Unit $unit): bool => filled($unit->parent_id) && in_array((int) $unit->parent_id, $led, true),
        );
    }

    /**
     * Determine whether the member may amend the report now it is submitted.
     *
     * The same members who may file for its unit or evolution.
     */
    public static function canAmend(User $user, AfterActionReport $report): bool
    {
        return ! $report->isDraft() && static::canFile($user, $report->evolution, $report->unit);
    }

    /**
     * Determine whether the member may read the report.
     *
     * A draft is read by its author, the chain of its unit, and staff; once submitted, by its roll too,
     * whether or not it has since been reviewed or returned.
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
     * Write the given states to the roll, adding and removing members.
     *
     * Members left out are removed, unless they are expected at the evolution.
     *
     * @param  SupportCollection<int, RollState|null>  $states
     */
    protected static function writeRoll(AfterActionReport $report, SupportCollection $states): void
    {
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
    }

    /**
     * Get the state of each member on the roll, keyed by member.
     *
     * @return SupportCollection<int, RollState|null>
     */
    protected static function rollStates(AfterActionReport $report): SupportCollection
    {
        return $report->roll()->get()->mapWithKeys(function (AfterActionReportRoll $entry): array {
            $state = $entry->getAttribute('state');

            return [(int) $entry->user_id => $state instanceof RollState ? $state : null];
        });
    }

    /**
     * List the members whose place on the roll changed, with each state.
     *
     * @param  SupportCollection<int, RollState|null>  $before
     * @param  SupportCollection<int, RollState|null>  $after
     * @return list<array{user_id: int, name: string|null, from: string|null, to: string|null}>
     */
    protected static function rollChanges(SupportCollection $before, SupportCollection $after): array
    {
        $changed = $before->keys()
            ->merge($after->keys())
            ->unique()
            ->filter(fn (int $userId): bool => $before->get($userId) !== $after->get($userId)
                || $before->has($userId) !== $after->has($userId))
            ->values();

        $names = User::query()->whereKey($changed->all())->pluck('name', 'id');

        return $changed
            ->map(fn (int $userId): array => [
                'user_id' => $userId,
                'name' => $names->get($userId),
                'from' => $before->get($userId)?->value,
                'to' => $after->get($userId)?->value,
            ])
            ->all();
    }

    /**
     * Bring the records the evolution produces in line with the roll.
     *
     * @param  array<int, int>  $removedMemberIds  the members taken off the roll
     *
     * @throws Throwable when a record cannot be saved
     */
    protected static function syncRecords(AfterActionReport $report, array $removedMemberIds): void
    {
        $evolution = $report->evolution;

        if ($evolution instanceof Evolution) {
            collect($removedMemberIds)->each(
                fn (int $userId) => DerivedRecordService::forget($evolution, $userId),
            );
        }

        DerivedRecordService::syncForReport($report);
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
