<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Models\Position;
use App\Models\Slot;
use App\Models\Unit;
use App\Models\UnitSlot;
use App\Models\User;
use App\Services\ChainOfCommandService;

trait BuildsChainOfCommand
{
    protected Position $commander;

    protected Position $rifleman;

    protected Unit $battalion;

    protected Unit $company;

    protected Unit $platoon;

    protected Unit $otherCompany;

    /**
     * Build a battalion of two companies, one with a platoon, and positions.
     */
    protected function buildChainOfCommand(): void
    {
        $this->commander = Position::factory()->createQuietly(['leadership' => true]);
        $this->rifleman = Position::factory()->createQuietly();

        $this->battalion = Unit::factory()->createQuietly(['name' => 'First Battalion']);
        $this->company = Unit::factory()->createQuietly([
            'name' => 'Alpha Company',
            'parent_id' => $this->battalion->getKey(),
        ]);
        $this->platoon = Unit::factory()->createQuietly([
            'name' => 'First Platoon',
            'parent_id' => $this->company->getKey(),
        ]);
        $this->otherCompany = Unit::factory()->createQuietly([
            'name' => 'Bravo Company',
            'parent_id' => $this->battalion->getKey(),
        ]);
    }

    protected function member(Unit $unit, Position $position): User
    {
        return User::factory()->createQuietly([
            'unit_id' => $unit->getKey(),
            'position_id' => $position->getKey(),
        ]);
    }

    protected function staff(): User
    {
        $staff = User::factory()->unassigned()->createQuietly();
        $staff->givePermissionTo(ChainOfCommandService::STAFF_PERMISSION);

        return $staff;
    }

    protected function unitSlot(Unit $unit, Position $position): UnitSlot
    {
        $slot = Slot::factory()->createQuietly(['position_id' => $position->getKey()]);

        $unit->slots()->attach($slot);

        return UnitSlot::query()
            ->where('unit_id', $unit->getKey())
            ->where('slot_id', $slot->getKey())
            ->sole();
    }
}
