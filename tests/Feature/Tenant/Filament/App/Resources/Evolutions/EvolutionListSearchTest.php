<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\Evolutions;

use App\Filament\App\Resources\Evolutions\Pages\ListEvolutions;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class EvolutionListSearchTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    /**
     * @return Generator<string, array{string}>
     */
    public static function searches(): Generator
    {
        yield 'the name of its event' => ['Range Day'];
        yield 'the location of its event' => ['Range 4'];
        yield 'a participating unit' => ['Alpha Company'];
        yield 'its catalog entry' => ['Marksmanship'];
        yield 'its objective' => ['service rifle'];
        yield 'the label of its report mode' => ['No Report'];
        yield 'the label of the record it produces' => ['Training'];
    }

    #[DataProvider('searches')]
    public function test_an_evolution_is_found_by(string $search): void
    {
        $this->buildChainOfCommand();
        $this->actingAs($this->staff());

        $rangeDay = Evolution::factory()
            ->for(Event::factory()->state(['name' => 'Range Day', 'location' => 'Range 4', 'all_day' => false]))
            ->fromCatalog(EvolutionCatalog::factory()->createQuietly(['name' => 'Marksmanship']))
            ->forUnits($this->company)
            ->withoutReport()
            ->createQuietly([
                'objective' => 'Qualify every member on the service rifle.',
                'record_type' => EvolutionRecordType::TRAINING,
            ]);
        $patrol = Evolution::factory()
            ->for(Event::factory()->state(['name' => 'Night Patrol', 'location' => 'Sector 2', 'all_day' => false]))
            ->forUnits($this->otherCompany)
            ->createQuietly(['objective' => 'Hold the line until dawn.']);

        Livewire::test(ListEvolutions::class)
            ->searchTable($search)
            ->assertCanSeeTableRecords([$rangeDay])
            ->assertCanNotSeeTableRecords([$patrol]);
    }
}
