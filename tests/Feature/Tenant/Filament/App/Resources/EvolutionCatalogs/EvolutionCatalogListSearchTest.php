<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\EvolutionCatalogs;

use App\Filament\App\Resources\EvolutionCatalogs\Pages\ListEvolutionCatalogs;
use App\Models\Competency;
use App\Models\Credential;
use App\Models\Enums\EvolutionRecordType;
use App\Models\EvolutionCatalog;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class EvolutionCatalogListSearchTest extends TenantTestCase
{
    /**
     * @return Generator<string, array{string}>
     */
    public static function searches(): Generator
    {
        yield 'name' => ['Land Navigation'];
        yield 'description' => ['compass and map'];
        yield 'objective' => ['four points at night'];
        yield 'record type label' => ['Training'];
        yield 'record text' => ['Completed the course'];
        yield 'competency name' => ['Orienteering'];
        yield 'credential name' => ['Pathfinder Badge'];
    }

    #[DataProvider('searches')]
    public function test_the_catalog_is_searchable_by_every_visible_text_value(string $search): void
    {
        $admin = User::factory()->unassigned()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);

        $navigation = EvolutionCatalog::factory()->createQuietly([
            'name' => 'Land Navigation',
            'description' => 'Movement by compass and map.',
            'objective' => 'Navigate between four points at night.',
            'record_type' => EvolutionRecordType::TRAINING,
            'record_text' => 'Completed the course.',
        ]);
        $navigation->competencies()->attach(Competency::factory()->createQuietly(['name' => 'Orienteering']));
        $navigation->credentials()->attach(Credential::factory()->createQuietly(['name' => 'Pathfinder Badge']));

        $patrol = EvolutionCatalog::factory()->createQuietly([
            'name' => 'Presence Patrol',
            'description' => 'A routine patrol.',
            'objective' => 'Patrol the assigned sector.',
            'record_type' => EvolutionRecordType::COMBAT,
            'record_text' => 'Took part in a patrol.',
        ]);

        Livewire::test(ListEvolutionCatalogs::class)
            ->searchTable($search)
            ->assertCanSeeTableRecords([$navigation])
            ->assertCanNotSeeTableRecords([$patrol]);
    }
}
