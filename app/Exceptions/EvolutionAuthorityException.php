<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Unit;
use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

use function sprintf;

class EvolutionAuthorityException extends Exception implements ShouldntReport
{
    public int $status = 422;

    public static function cannotActFor(Unit $unit): self
    {
        return new self(sprintf(
            'You can only schedule an evolution for a unit you lead or sit above, and %s is not one of them.',
            $unit->name,
        ));
    }
}
