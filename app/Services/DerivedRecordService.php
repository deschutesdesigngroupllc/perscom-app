<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\CombatRecord;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\RollState;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\ServiceRecord;
use App\Models\TrainingRecord;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

use function sprintf;

class DerivedRecordService
{
    /**
     * Give each member marked Present the record the evolution produces.
     *
     * Members marked otherwise lose the record the evolution gave them. A draft produces no
     * records.
     *
     * @throws Throwable when a record cannot be saved
     */
    public static function syncForReport(AfterActionReport $report): void
    {
        $evolution = $report->evolution()->first();

        if (! $evolution instanceof Evolution || $report->isDraft()) {
            return;
        }

        DB::transaction(function () use ($report, $evolution): void {
            static::removeOtherTypes($evolution);

            $report->roll()->get()->each(function (AfterActionReportRoll $entry) use ($report, $evolution): void {
                if ($entry->state === RollState::PRESENT) {
                    static::ensure($evolution, (int) $entry->user_id, $report->submitted_by_id);

                    return;
                }

                static::remove($evolution, (int) $entry->user_id);
            });
        });
    }

    /**
     * Take back the record the evolution gave a member taken off its roll.
     */
    public static function forget(Evolution $evolution, int $userId): void
    {
        static::remove($evolution, $userId);
    }

    /**
     * Give or take back the record as the member's attendance is marked.
     *
     * Does nothing for an evolution that takes an After-Action Report, whose roll owns its records.
     *
     * @throws Throwable when a record cannot be saved
     */
    public static function syncForAttendance(EventRegistration $registration): void
    {
        $event = $registration->event;

        if (! $event instanceof Event) {
            return;
        }

        $evolution = EvolutionService::decorating($event, $registration->event_occurrence_id);

        if (! $evolution instanceof Evolution || $evolution->requiresReport()) {
            return;
        }

        DB::transaction(function () use ($registration, $evolution): void {
            static::removeOtherTypes($evolution);

            if ($registration->status === EventRegistrationStatus::ATTENDED) {
                static::ensure($evolution, (int) $registration->user_id, $evolution->author_id);

                return;
            }

            static::remove($evolution, (int) $registration->user_id);
        });
    }

    /**
     * Set the record the evolution produces and the text it starts with.
     *
     * Changes nothing once a report of the evolution is submitted.
     */
    public static function chooseRecord(Evolution $evolution, EvolutionRecordType $type, ?string $text): void
    {
        if (static::recordIsLocked($evolution)) {
            return;
        }

        $evolution->update([
            'record_type' => $type,
            'record_text' => $type === EvolutionRecordType::NONE ? $evolution->record_text : $text,
        ]);
    }

    /**
     * Determine whether a submitted report has settled the record produced.
     */
    public static function recordIsLocked(Evolution $evolution): bool
    {
        return AfterActionReport::query()
            ->where('evolution_id', $evolution->getKey())
            ->where('status', '!=', AfterActionReportStatus::DRAFT)
            ->exists();
    }

    /**
     * Count the records the evolution has produced.
     */
    public static function recordCount(Evolution $evolution): int
    {
        return (int) collect(EvolutionRecordType::cases())
            ->map(fn (EvolutionRecordType $type): ?string => $type->model())
            ->filter()
            ->sum(fn (string $model): int => $model::query()->where('evolution_id', $evolution->getKey())->count());
    }

    /**
     * Make sure the member holds one record of the type the evolution produces.
     */
    protected static function ensure(Evolution $evolution, int $userId, ?int $authorId): void
    {
        $type = $evolution->record_type;
        $model = $type instanceof EvolutionRecordType ? $type->model() : null;

        if ($model === null) {
            return;
        }

        $exists = $model::query()
            ->where('evolution_id', $evolution->getKey())
            ->where('user_id', $userId)
            ->exists();

        if ($exists) {
            return;
        }

        $record = $model::query()->create([
            'user_id' => $userId,
            'evolution_id' => $evolution->getKey(),
            'author_id' => $authorId,
            'text' => static::text($evolution),
            ...($model === TrainingRecord::class
                ? ['event_id' => $evolution->event_id, 'event_occurrence_id' => $evolution->event_occurrence_id]
                : []),
        ]);

        if ($record instanceof TrainingRecord) {
            static::grant($record, $evolution);
        }
    }

    /**
     * Attach the competencies and credentials the catalog entry grants.
     *
     * Credentials are issued on the date of the evolution.
     */
    protected static function grant(TrainingRecord $record, Evolution $evolution): void
    {
        $entry = $evolution->catalogEntry;

        if (! $entry instanceof EvolutionCatalog) {
            return;
        }

        $record->competencies()->attach($entry->competencies()->pluck('competencies.id')->all());

        $record->credentials()->attach(
            $entry->credentials()->pluck('credentials.id')->all(),
            ['issued_at' => $evolution->startsAt() ?? now()],
        );
    }

    /**
     * Delete the records the evolution produced, for one member or for all.
     *
     * Only ever touches records linked to the evolution, never one entered by hand.
     */
    protected static function remove(Evolution $evolution, ?int $userId = null, ?EvolutionRecordType $keep = null): void
    {
        collect(EvolutionRecordType::cases())
            ->reject(fn (EvolutionRecordType $type): bool => $type === $keep)
            ->map(fn (EvolutionRecordType $type): ?string => $type->model())
            ->filter()
            ->each(fn (string $model) => $model::query()
                ->where('evolution_id', $evolution->getKey())
                ->when($userId, fn ($query, int $userId) => $query->where('user_id', $userId))
                ->get()
                ->each(fn (TrainingRecord|CombatRecord|ServiceRecord $record): ?bool => $record->delete()));
    }

    /**
     * Delete the records left from a type the evolution no longer produces.
     */
    protected static function removeOtherTypes(Evolution $evolution): void
    {
        static::remove($evolution, keep: $evolution->record_type);
    }

    /**
     * Get the text a record starts with.
     *
     * Falls back to a sentence naming the evolution and its date.
     */
    protected static function text(Evolution $evolution): string
    {
        if (filled($evolution->record_text)) {
            return $evolution->record_text;
        }

        $name = $evolution->event->name ?? 'an evolution';
        $starts = $evolution->startsAt();

        return $starts instanceof CarbonInterface
            ? sprintf(
                'Attended %s on %s.',
                $name,
                $starts->copy()->setTimezone(ScheduleService::timezone())->toFormattedDayDateString(),
            )
            : sprintf('Attended %s.', $name);
    }
}
