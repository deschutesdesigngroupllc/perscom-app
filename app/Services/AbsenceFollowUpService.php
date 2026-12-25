<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\Automations\ScheduledTriggerFired;
use App\Models\AbsenceEscalation;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\AutomationTrigger;
use App\Models\Enums\RollState;
use App\Models\Enums\WebhookEvent;
use App\Models\Evolution;
use App\Models\Status;
use App\Models\Unit;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\Tenant\ConsecutiveAbsencesReached;
use App\Notifications\Tenant\MemberMarkedAbsent;
use App\Settings\AbsenceSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

use function sprintf;

class AbsenceFollowUpService
{
    /**
     * Count the member's most recent consecutive unexcused absences.
     *
     * Evolutions are taken newest first: Present ends the count, and Excused neither adds to it nor
     * ends it.
     */
    public static function consecutiveAbsences(User $member): int
    {
        return static::streak(static::history($member))->count();
    }

    /**
     * Get the evolutions in the member's current run of absences, newest first.
     *
     * @return SupportCollection<int, Evolution>
     */
    public static function missedEvolutions(User $member): SupportCollection
    {
        return static::streak(static::history($member))
            ->map(fn (AfterActionReportRoll $entry): ?Evolution => $entry->report?->evolution)
            ->filter()
            ->values();
    }

    /**
     * Follow up the absences on a report that was submitted or amended.
     *
     * Call it once the report is saved, since it notifies members and fires triggers.
     *
     * @param  SupportCollection<int, RollState|null>|null  $previousStates  the roll before an amendment
     *
     * @throws Throwable when an escalation cannot be saved
     */
    public static function followUp(AfterActionReport $report, ?SupportCollection $previousStates = null): void
    {
        $evolution = $report->evolution;

        if ($report->isDraft() || ! $evolution instanceof Evolution || $evolution->isCancelled()) {
            return;
        }

        $states = $report->roll()->get()->mapWithKeys(fn (AfterActionReportRoll $entry): array => [
            (int) $entry->user_id => $entry->state,
        ]);

        $changed = $states->keys()
            ->merge($previousStates?->keys() ?? [])
            ->unique()
            ->filter(fn (int $userId): bool => ! $previousStates instanceof SupportCollection
                || $previousStates->get($userId) !== $states->get($userId));

        User::query()->whereKey($changed->all())->get()->each(fn (User $member) => static::followUpMember(
            $member,
            $report,
            $states->get((int) $member->getKey()),
            $previousStates?->get((int) $member->getKey()),
        ));
    }

    /**
     * Follow up one member whose place on the report's roll changed.
     *
     * @throws Throwable when an escalation cannot be saved
     */
    protected static function followUpMember(
        User $member,
        AfterActionReport $report,
        ?RollState $state,
        ?RollState $previous,
    ): void {
        $history = static::history($member);
        $streak = static::streak($history);

        if ($previous === RollState::ABSENT) {
            static::withdrawCorrected($member, $history);
        }

        if ($state === RollState::ABSENT) {
            static::markedAbsent($member, $report, $streak->count());
        }

        /** @var AbsenceSettings $settings */
        $settings = resolve(AbsenceSettings::class);
        $threshold = $settings->threshold();

        if ($threshold === null || $streak->count() < $threshold) {
            return;
        }

        $before = static::streak(static::historyBefore($history, $report, $member, $previous))->count();

        if ($before >= $threshold || static::alreadyEscalated($member, $streak)) {
            return;
        }

        static::escalate($member, $report, $streak->count(), $settings);
    }

    /**
     * Tell the member they were marked Absent, and fire the trigger.
     */
    protected static function markedAbsent(User $member, AfterActionReport $report, int $count): void
    {
        /** @var AbsenceSettings $settings */
        $settings = resolve(AbsenceSettings::class);

        if ($settings->notify_absent_member) {
            Notification::send($member, new MemberMarkedAbsent($report));
        }

        static::fire($member, $report, $count, AutomationTrigger::USER_ABSENT, WebhookEvent::USER_ABSENT);
    }

    /**
     * Record that the member reached the threshold, and act on it.
     *
     * @throws Throwable when the escalation cannot be saved
     */
    protected static function escalate(
        User $member,
        AfterActionReport $report,
        int $count,
        AbsenceSettings $settings,
    ): void {
        $status = filled($settings->status_id) ? Status::query()->find($settings->status_id) : null;
        $applies = $status instanceof Status && (int) $member->status_id !== (int) $status->getKey();

        $escalation = DB::transaction(function () use ($member, $report, $count, $status, $applies) {
            $escalation = AbsenceEscalation::query()->create([
                'user_id' => $member->getKey(),
                'after_action_report_id' => $report->getKey(),
                'status_id' => $applies ? $status?->getKey() : null,
                'previous_status_id' => $applies ? $member->status_id : null,
                'consecutive_absences' => $count,
            ]);

            if ($applies && $status instanceof Status) {
                static::applyStatus($member, $status, sprintf(
                    'Marked %s after %d consecutive unexcused absences.',
                    $status->name,
                    $count,
                ));
            }

            return $escalation;
        });

        static::fire(
            $member,
            $report,
            $count,
            AutomationTrigger::USER_CONSECUTIVE_ABSENCES,
            WebhookEvent::USER_CONSECUTIVE_ABSENCES,
        );

        $leadership = $settings->notify_leadership ? static::leadership($member) : new Collection;

        if ($leadership->isNotEmpty()) {
            Notification::send($leadership, new ConsecutiveAbsencesReached($escalation));
        }
    }

    /**
     * Withdraw the member's escalations a corrected absence no longer supports.
     *
     * @param  SupportCollection<int, AfterActionReportRoll>  $history
     *
     * @throws Throwable when an escalation cannot be withdrawn
     */
    protected static function withdrawCorrected(User $member, SupportCollection $history): void
    {
        /** @var AbsenceSettings $settings */
        $settings = resolve(AbsenceSettings::class);

        AbsenceEscalation::query()
            ->where('user_id', $member->getKey())
            ->with('report.evolution.event', 'report.evolution.occurrence', 'previousStatus')
            ->get()
            ->filter(function (AbsenceEscalation $escalation) use ($history, $settings): bool {
                $report = $escalation->report;
                $needed = min(
                    $settings->threshold() ?? $escalation->consecutive_absences,
                    $escalation->consecutive_absences,
                );

                return $report instanceof AfterActionReport && static::runAround($history, $report)->count() < $needed;
            })
            ->each(fn (AbsenceEscalation $escalation) => static::withdraw($escalation, $member));
    }

    /**
     * Delete the escalation and give the member back the status it replaced.
     *
     * A status the member was given since the escalation is left as it is.
     *
     * @throws Throwable when the escalation cannot be withdrawn
     */
    protected static function withdraw(AbsenceEscalation $escalation, User $member): void
    {
        DB::transaction(function () use ($escalation, $member): void {
            $previous = $escalation->previousStatus;

            if (filled($escalation->status_id) && (int) $member->status_id === (int) $escalation->status_id) {
                if ($previous instanceof Status) {
                    static::applyStatus($member, $previous, sprintf(
                        'Returned to %s after an absence was corrected.',
                        $previous->name,
                    ));
                } else {
                    $member->forceFill(['status_id' => null])->save();
                }
            }

            $escalation->delete();
        });
    }

    /**
     * Give the member the status, keeping the reason in their status history.
     */
    protected static function applyStatus(User $member, Status $status, string $text): void
    {
        $member->statuses()->attach($status->getKey(), ['text' => $text]);

        $member->forceFill(['status_id' => $status->getKey()])->save();
    }

    /**
     * Fire the automation trigger and the webhooks for the member.
     */
    protected static function fire(
        User $member,
        AfterActionReport $report,
        int $count,
        AutomationTrigger $trigger,
        WebhookEvent $webhookEvent,
    ): void {
        $context = [
            'after_action_report_id' => (int) $report->getKey(),
            'evolution_id' => (int) $report->evolution_id,
            'evolution_name' => $report->evolution?->event?->name,
            'consecutive_absences' => $count,
        ];

        event(new ScheduledTriggerFired(subject: $member, trigger: $trigger, additionalContext: $context));

        $payload = [...$member->withoutRelations()->toArray(), ...$context];

        Webhook::query()
            ->whereJsonContains('events', [$webhookEvent->value])
            ->each(function (Webhook $webhook) use ($webhookEvent, $payload): void {
                WebhookService::dispatch($webhook, $webhookEvent->value, $payload);
            });
    }

    /**
     * Get who is told about the member: their unit's leaders, else the next up.
     *
     * The member is never told about themselves; a member without a unit answers to staff.
     *
     * @return Collection<int, User>
     */
    protected static function leadership(User $member): Collection
    {
        $unit = filled($member->unit_id) ? Unit::query()->withoutGlobalScopes()->find($member->unit_id) : null;

        if (! $unit instanceof Unit) {
            return static::without($member, ChainOfCommandService::staff());
        }

        $responsible = static::without($member, ChainOfCommandService::responsible($unit));

        return $responsible->isNotEmpty()
            ? $responsible
            : static::without($member, ChainOfCommandService::superiors($unit));
    }

    /**
     * @param  Collection<int, User>  $leaders
     * @return Collection<int, User>
     */
    protected static function without(User $member, Collection $leaders): Collection
    {
        return $leaders->reject(fn (User $leader): bool => $leader->is($member))->values();
    }

    /**
     * Determine whether the run of absences has already been escalated.
     *
     * @param  SupportCollection<int, AfterActionReportRoll>  $streak
     */
    protected static function alreadyEscalated(User $member, SupportCollection $streak): bool
    {
        return AbsenceEscalation::query()
            ->where('user_id', $member->getKey())
            ->whereIn('after_action_report_id', $streak->pluck('after_action_report_id')->all())
            ->exists();
    }

    /**
     * Get the member's place on every submitted roll, newest evolution first.
     *
     * Drafts, cancelled evolutions, and unmarked entries are left out.
     *
     * @return SupportCollection<int, AfterActionReportRoll>
     */
    protected static function history(User $member): SupportCollection
    {
        return AfterActionReportRoll::query()
            ->where('user_id', $member->getKey())
            ->whereNotNull('state')
            ->whereHas('report', fn ($query) => $query->where('status', '!=', AfterActionReportStatus::DRAFT))
            ->with('report.evolution.event', 'report.evolution.occurrence')
            ->get()
            ->filter(function (AfterActionReportRoll $entry): bool {
                $evolution = $entry->report?->evolution;

                return $evolution instanceof Evolution && ! $evolution->isCancelled();
            })
            ->toBase()
            ->pipe(static::newestFirst(...));
    }

    /**
     * Get the history as it stood before the report's roll changed.
     *
     * @param  SupportCollection<int, AfterActionReportRoll>  $history
     * @return SupportCollection<int, AfterActionReportRoll>
     */
    protected static function historyBefore(
        SupportCollection $history,
        AfterActionReport $report,
        User $member,
        ?RollState $previous,
    ): SupportCollection {
        $others = $history->reject(
            fn (AfterActionReportRoll $entry): bool => (int) $entry->after_action_report_id === (int) $report->getKey(),
        );

        if (! $previous instanceof RollState) {
            return $others->values();
        }

        $entry = new AfterActionReportRoll([
            'after_action_report_id' => $report->getKey(),
            'user_id' => $member->getKey(),
            'state' => $previous,
        ]);

        return static::newestFirst($others->push($entry->setRelation('report', $report)));
    }

    /**
     * Get the absences at the head of the history, up to the last time Present.
     *
     * @param  SupportCollection<int, AfterActionReportRoll>  $history
     * @return SupportCollection<int, AfterActionReportRoll>
     */
    protected static function streak(SupportCollection $history): SupportCollection
    {
        return $history
            ->takeUntil(fn (AfterActionReportRoll $entry): bool => $entry->state === RollState::PRESENT)
            ->filter(fn (AfterActionReportRoll $entry): bool => $entry->state === RollState::ABSENT)
            ->values();
    }

    /**
     * Get the absences in the unbroken run that includes the report.
     *
     * When the member is now Present on the report, the run is the one that follows it.
     *
     * @param  SupportCollection<int, AfterActionReportRoll>  $history
     * @return SupportCollection<int, AfterActionReportRoll>
     */
    protected static function runAround(SupportCollection $history, AfterActionReport $report): SupportCollection
    {
        $position = static::position($report);
        $isPresent = fn (AfterActionReportRoll $entry): bool => $entry->state === RollState::PRESENT;
        $compare = fn (AfterActionReportRoll $entry): int => static::position($entry->report) <=> $position;

        $newer = $history->filter(fn (AfterActionReportRoll $entry): bool => $compare($entry) > 0);
        $older = $history->filter(fn (AfterActionReportRoll $entry): bool => $compare($entry) < 0);
        $at = $history->first(fn (AfterActionReportRoll $entry): bool => $compare($entry) === 0);

        $run = $newer->reverse()->takeUntil($isPresent);

        if ($at instanceof AfterActionReportRoll && $isPresent($at)) {
            return static::absences($run);
        }

        return static::absences($run->merge([$at])->filter()->merge($older->takeUntil($isPresent)));
    }

    /**
     * @param  SupportCollection<int, AfterActionReportRoll>  $entries
     * @return SupportCollection<int, AfterActionReportRoll>
     */
    protected static function absences(SupportCollection $entries): SupportCollection
    {
        return $entries
            ->filter(fn (AfterActionReportRoll $entry): bool => $entry->state === RollState::ABSENT)
            ->values();
    }

    /**
     * @param  SupportCollection<int, AfterActionReportRoll>  $entries
     * @return SupportCollection<int, AfterActionReportRoll>
     */
    protected static function newestFirst(SupportCollection $entries): SupportCollection
    {
        return $entries
            ->sort(fn (AfterActionReportRoll $a, AfterActionReportRoll $b): int => static::position($b->report)
                <=> static::position($a->report))
            ->values();
    }

    /**
     * Get where the report falls in time: its evolution's start, then its key.
     *
     * @return array{int, int}
     */
    protected static function position(?AfterActionReport $report): array
    {
        return [
            (int) $report?->evolution?->startsAt()?->getTimestamp(),
            (int) $report?->getKey(),
        ];
    }
}
