<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources;

use App\Filament\App\Resources\PositionResource\Pages\EditPosition;
use App\Filament\App\Resources\UnitResource\Pages\ListUnits;
use App\Models\Position;
use App\Models\Unit;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;

class LeadershipPositionTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->unassigned()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);
    }

    public function test_an_administrator_can_flag_a_position_as_leadership(): void
    {
        $position = Position::factory()->createQuietly();

        Livewire::test(EditPosition::class, ['record' => $position->getKey()])
            ->assertFormSet(['leadership' => false])
            ->fillForm(['leadership' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($position->refresh()->leadership);
    }

    public function test_the_units_list_shows_who_leads_each_unit(): void
    {
        $unit = Unit::factory()->createQuietly();
        $leader = User::factory()->createQuietly([
            'name' => 'Avery Stone',
            'unit_id' => $unit->getKey(),
            'position_id' => Position::factory()->createQuietly(['leadership' => true])->getKey(),
        ]);

        Livewire::test(ListUnits::class)
            ->assertTableColumnStateSet('leaders', [$leader->name], $unit);
    }
}
