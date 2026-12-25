<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Models\AssignmentRecord;
use App\Models\Enums\AssignmentRecordType;
use App\Models\Position;
use App\Models\User;
use App\Services\ChainOfCommandService;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class ChainOfCommandServiceTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();
    }

    public function test_a_position_is_not_a_leadership_position_by_default(): void
    {
        $this->assertFalse(Position::factory()->createQuietly()->refresh()->leadership);
    }

    public function test_members_holding_a_leadership_position_in_a_unit_lead_it(): void
    {
        $leader = $this->member($this->platoon, $this->commander);
        $this->member($this->platoon, $this->rifleman);
        $this->member($this->company, $this->commander);

        $this->assertSame([$leader->getKey()], ChainOfCommandService::leaders($this->platoon)->modelKeys());
    }

    public function test_a_secondary_assignment_to_a_leadership_position_also_leads_the_unit(): void
    {
        $member = $this->member($this->company, $this->rifleman);

        AssignmentRecord::factory()->createQuietly([
            'user_id' => $member->getKey(),
            'unit_id' => $this->platoon->getKey(),
            'position_id' => $this->commander->getKey(),
            'type' => AssignmentRecordType::SECONDARY,
        ]);

        $this->assertSame([$member->getKey()], ChainOfCommandService::leaders($this->platoon)->modelKeys());
    }

    public function test_a_member_assigned_to_a_roster_slot_with_a_leadership_position_leads_the_unit(): void
    {
        $unitSlot = $this->unitSlot($this->platoon, $this->commander);
        $member = User::factory()->unassigned()->createQuietly();

        AssignmentRecord::factory()->create([
            'user_id' => $member->getKey(),
            'unit_slot_id' => $unitSlot->getKey(),
            'type' => AssignmentRecordType::PRIMARY,
        ]);

        $this->assertSame([$member->getKey()], ChainOfCommandService::leaders($this->platoon)->modelKeys());
        $this->assertTrue(ChainOfCommandService::leadsOrIsAbove($member->refresh(), $this->platoon));
    }

    public function test_a_roster_slot_follows_its_position_when_the_position_changes(): void
    {
        $unitSlot = $this->unitSlot($this->platoon, $this->rifleman);
        $member = User::factory()->unassigned()->createQuietly(['unit_slot_id' => $unitSlot->getKey()]);

        $this->assertSame([], ChainOfCommandService::leaders($this->platoon)->modelKeys());

        $unitSlot->slot->update(['position_id' => $this->commander->getKey()]);

        $this->assertSame([$member->getKey()], ChainOfCommandService::leaders($this->platoon)->modelKeys());
        $this->assertTrue(ChainOfCommandService::canActFor($member->refresh(), $this->platoon));
    }

    public function test_the_chain_runs_from_the_units_leaders_up_through_each_parent(): void
    {
        $platoonLeader = $this->member($this->platoon, $this->commander);
        $companyLeader = $this->member($this->company, $this->commander);
        $battalionLeader = $this->member($this->battalion, $this->commander);

        $this->assertSame(
            [$platoonLeader->getKey(), $companyLeader->getKey(), $battalionLeader->getKey()],
            ChainOfCommandService::chain($this->platoon)->modelKeys(),
        );
    }

    public function test_superiors_are_the_leaders_of_the_nearest_parent_that_has_any(): void
    {
        $this->member($this->platoon, $this->commander);
        $battalionLeader = $this->member($this->battalion, $this->commander);

        $this->assertSame([$battalionLeader->getKey()], ChainOfCommandService::superiors($this->platoon)->modelKeys());
    }

    public function test_responsible_falls_back_to_the_nearest_parent_then_to_staff(): void
    {
        $staff = User::factory()->unassigned()->createQuietly();
        $staff->givePermissionTo(ChainOfCommandService::STAFF_PERMISSION);

        $this->assertSame([$staff->getKey()], ChainOfCommandService::responsible($this->platoon)->modelKeys());

        $companyLeader = $this->member($this->company, $this->commander);

        $this->assertSame([$companyLeader->getKey()], ChainOfCommandService::responsible($this->platoon)->modelKeys());

        $platoonLeader = $this->member($this->platoon, $this->commander);

        $this->assertSame([$platoonLeader->getKey()], ChainOfCommandService::responsible($this->platoon)->modelKeys());
    }

    public function test_a_leader_may_act_for_their_unit_and_its_sub_units_only(): void
    {
        $companyLeader = $this->member($this->company, $this->commander);

        $this->assertEqualsCanonicalizing(
            [$this->company->getKey(), $this->platoon->getKey()],
            ChainOfCommandService::unitIdsFor($companyLeader),
        );
        $this->assertTrue(ChainOfCommandService::canActFor($companyLeader, $this->platoon));
        $this->assertTrue(ChainOfCommandService::leadsOrIsAbove($companyLeader, $this->platoon));
        $this->assertFalse(ChainOfCommandService::canActFor($companyLeader, $this->battalion));
    }

    public function test_a_member_without_a_leadership_position_may_act_for_no_unit(): void
    {
        $member = $this->member($this->platoon, $this->rifleman);

        $this->assertSame([], ChainOfCommandService::unitIdsFor($member));
        $this->assertFalse(ChainOfCommandService::canActFor($member, $this->platoon));
    }

    public function test_staff_may_act_for_any_unit_without_leading_it(): void
    {
        $staff = User::factory()->unassigned()->createQuietly();
        $staff->givePermissionTo(ChainOfCommandService::STAFF_PERMISSION);

        $this->assertTrue(ChainOfCommandService::canActFor($staff, $this->battalion));
        $this->assertFalse(ChainOfCommandService::leadsOrIsAbove($staff, $this->battalion));
    }
}
