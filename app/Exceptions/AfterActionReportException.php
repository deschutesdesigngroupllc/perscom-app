<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Unit;
use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

use function sprintf;

class AfterActionReportException extends Exception implements ShouldntReport
{
    public int $status = 422;

    public static function noReportNeeded(): self
    {
        return new self('This evolution takes no After-Action Report.');
    }

    public static function evolutionCancelled(): self
    {
        return new self('This date was cancelled, so there is nothing to report.');
    }

    public static function unitRequired(): self
    {
        return new self('This evolution takes one After-Action Report per unit, so choose the unit to file for.');
    }

    public static function unitNotAllowed(): self
    {
        return new self('This evolution takes one After-Action Report for the whole evolution, not one per unit.');
    }

    public static function unitNotParticipating(Unit $unit): self
    {
        return new self(sprintf('%s is not a participating unit of this evolution.', $unit->name));
    }

    public static function alreadyFiled(?Unit $unit = null): self
    {
        return new self($unit instanceof Unit
            ? sprintf('An After-Action Report has already been started for %s.', $unit->name)
            : 'An After-Action Report has already been started for this evolution.');
    }

    public static function cannotFile(?Unit $unit = null): self
    {
        return new self($unit instanceof Unit
            ? sprintf('You can only file for a unit you lead or sit above, and %s is not one of them.', $unit->name)
            : 'You can only file for an evolution when you lead or sit above one of its participating units.');
    }

    public static function notADraft(): self
    {
        return new self('This After-Action Report has already been submitted, so amend it instead.');
    }

    public static function rollIncomplete(int $unmarked, string $before = 'submitting'): self
    {
        return new self(sprintf(
            'Mark every member on the roll Present, Excused, or Absent before %s. %d still %s to be marked.',
            $before,
            $unmarked,
            $unmarked === 1 ? 'needs' : 'need',
        ));
    }

    public static function cannotReview(): self
    {
        return new self(
            'Only a leader above the unit that filed this After-Action Report, or staff, can review or return it, '
            .'and never the member who wrote or submitted it.',
        );
    }

    public static function notAwaitingReview(): self
    {
        return new self('Only a submitted After-Action Report can be marked reviewed.');
    }

    public static function cannotBeReturned(): self
    {
        return new self('Only a submitted or reviewed After-Action Report can be returned for correction.');
    }

    public static function reasonRequired(): self
    {
        return new self('Give a reason so the author knows what to correct.');
    }

    public static function notSubmitted(): self
    {
        return new self('This After-Action Report is still a draft, so save it instead of amending it.');
    }

    public static function cannotAmend(): self
    {
        return new self('You can only amend an After-Action Report for a unit you lead or sit above.');
    }
}
