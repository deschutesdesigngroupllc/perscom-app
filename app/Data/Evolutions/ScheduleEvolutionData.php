<?php

declare(strict_types=1);

namespace App\Data\Evolutions;

use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\NotificationChannel;
use App\Models\EvolutionSeries;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class ScheduleEvolutionData extends Data
{
    /**
     * @param  array<int, int>  $units  the units named on the evolution, without their sub-units
     * @param  array<int, NotificationChannel>  $announcementChannels  organization channels to post in
     * @param  array<string, mixed>  $schedule  how a repeating evolution repeats, as the schedule form gives it
     */
    public function __construct(
        public int $calendarId,
        public CarbonInterface $starts,
        public ?string $name = null,
        public ?CarbonInterface $ends = null,
        public ?int $evolutionCatalogId = null,
        public ?string $description = null,
        public ?string $location = null,
        public ?string $objective = null,
        public EvolutionReportMode $reportMode = EvolutionReportMode::PER_UNIT,
        public ?EvolutionRecordType $recordType = null,
        public ?string $recordText = null,
        public bool $registrationEnabled = true,
        public array $units = [],
        public array $announcementChannels = [],
        public array $schedule = [],
        public int $lookaheadDays = EvolutionSeries::DEFAULT_LOOKAHEAD_DAYS,
    ) {}
}
