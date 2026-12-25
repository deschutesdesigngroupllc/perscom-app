<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\AfterActionReports;

use App\Filament\App\Resources\AfterActionReports\Pages\ListAfterActionReports;
use App\Models\AfterActionReport;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\User;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class AfterActionReportListSearchTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    /**
     * @return Generator<string, array{string}>
     */
    public static function searches(): Generator
    {
        yield 'the name of its evolution' => ['Range Day'];
        yield 'its unit' => ['Alpha Company'];
        yield 'its author' => ['Jane Ramirez'];
        yield 'the member who submitted it' => ['Omar Whitfield'];
        yield 'its summary' => ['weather closed the range'];
        yield 'its objective' => ['service rifle'];
        yield 'what to sustain' => ['safety briefs'];
        yield 'what to improve' => ['an hour earlier'];
        yield 'the label of its status' => ['Submitted'];
    }

    #[DataProvider('searches')]
    public function test_a_report_is_found_by(string $search): void
    {
        $this->buildChainOfCommand();
        $this->actingAs($this->staff());

        $rangeDay = AfterActionReport::factory()
            ->for(Evolution::factory()->for(Event::factory()->state(['name' => 'Range Day', 'all_day' => false])))
            ->forUnit($this->company)
            ->submitted(User::factory()->createQuietly(['name' => 'Omar Whitfield']))
            ->createQuietly([
                'author_id' => User::factory()->createQuietly(['name' => 'Jane Ramirez'])->getKey(),
                'objective' => 'Qualify every member on the service rifle.',
                'summary' => 'Two relays fired before the weather closed the range.',
                'sustain' => 'Range safety briefs.',
                'improve' => 'Start an hour earlier.',
            ]);
        $patrol = AfterActionReport::factory()
            ->for(Evolution::factory()->for(Event::factory()->state(['name' => 'Night Patrol', 'all_day' => false])))
            ->forUnit($this->otherCompany)
            ->createQuietly([
                'objective' => 'Hold the line until dawn.',
                'summary' => 'The line held.',
                'sustain' => 'Radio discipline.',
                'improve' => 'Carry more water.',
            ]);

        Livewire::test(ListAfterActionReports::class)
            ->searchTable($search)
            ->assertCanSeeTableRecords([$rangeDay])
            ->assertCanNotSeeTableRecords([$patrol]);
    }
}
