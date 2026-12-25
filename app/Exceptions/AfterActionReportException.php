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
        return new self('This After-Action Report has been submitted and can no longer be changed.');
    }

    public static function rollIncomplete(int $unmarked): self
    {
        return new self(sprintf(
            'Mark every member on the roll Present, Excused, or Absent before submitting. %d still %s to be marked.',
            $unmarked,
            $unmarked === 1 ? 'needs' : 'need',
        ));
    }
}
