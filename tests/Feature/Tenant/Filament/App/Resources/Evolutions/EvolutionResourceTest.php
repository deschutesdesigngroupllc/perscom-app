<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\Evolutions;

use App\Filament\App\Resources\EventResource;
use App\Filament\App\Resources\Evolutions\Pages\CreateEvolution;
use App\Filament\App\Resources\Evolutions\Pages\EditEvolution;
use App\Filament\App\Resources\Evolutions\Pages\ListEvolutions;
use App\Filament\App\Resources\Evolutions\Pages\ViewEvolution;
use App\Filament\App\Resources\Evolutions\Schemas\EvolutionForm;
use App\Models\AfterActionReport;
use App\Models\Calendar;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use App\Models\Role;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsChainOfCommand;

class EvolutionResourceTest extends TenantTestCase
{
    use BuildsChainOfCommand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildChainOfCommand();
    }

    /**
     * @return Generator<string, array{string, bool, bool, bool}>
     */
    public static function actors(): Generator
    {
        yield 'the leader of the unit' => ['unit leader', true, true, true];
        yield 'the leader of a parent unit' => ['parent leader', true, true, true];
        yield 'the leader of an unrelated unit' => ['unrelated leader', false, false, true];
        yield 'staff' => ['staff', true, true, true];
        yield 'a member of the unit' => ['member', true, false, false];
        yield 'a member of another unit' => ['outsider', false, false, false];
    }

    #[DataProvider('actors')]
    public function test_authority_over_an_evolution_follows_the_chain_of_command(
        string $actor,
        bool $views,
        bool $manages,
        bool $schedules,
    ): void {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $user = $this->actor($actor);

        $this->assertSame($views, $user->can('view', $evolution));
        $this->assertSame($manages, $user->can('update', $evolution));
        $this->assertSame($manages, $user->can('delete', $evolution));
        $this->assertSame($schedules, $user->can('create', Evolution::class));
    }

    #[DataProvider('actors')]
    public function test_the_list_holds_only_the_evolutions_a_member_may_view(string $actor, bool $views): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($this->actor($actor));

        $list = Livewire::test(ListEvolutions::class)->assertOk();

        $views
            ? $list->assertCanSeeTableRecords([$evolution])
            : $list->assertCanNotSeeTableRecords([$evolution]);
    }

    public function test_a_member_of_a_sub_unit_sees_an_evolution_that_names_the_unit_above(): void
    {
        $evolution = Evolution::factory()->forUnits($this->company)->createQuietly();
        $this->actingAs($this->member($this->platoon, $this->rifleman));

        Livewire::test(ListEvolutions::class)->assertCanSeeTableRecords([$evolution]);
    }

    public function test_a_leader_schedules_an_evolution_for_their_unit(): void
    {
        $leader = $this->member($this->company, $this->commander);
        $this->actingAs($leader);
        $calendar = Calendar::factory()->createQuietly();

        Livewire::test(CreateEvolution::class)
            ->fillForm([
                'name' => 'Range Day',
                'objective' => 'Qualify every member on the service rifle.',
                'calendar_id' => $calendar->getKey(),
                'starts' => '2027-01-10 18:00:00',
                'ends' => '2027-01-10 20:00:00',
                'location' => 'Range 4',
                'units' => [$this->platoon->getKey()],
                'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION,
            ])
            ->call('create')
            ->assertHasNoErrors();

        $evolution = Evolution::query()->sole();

        $this->assertSame('Range Day', $evolution->event->name);
        $this->assertSame('Range 4', $evolution->event->location);
        $this->assertSame($calendar->getKey(), $evolution->event->calendar_id);
        $this->assertSame(EvolutionReportMode::WHOLE_EVOLUTION, $evolution->report_mode);
        $this->assertSame([$this->platoon->getKey()], $evolution->units->modelKeys());
        $this->assertTrue($evolution->author->is($leader));
    }

    public function test_choosing_a_catalog_entry_pre_fills_the_evolution(): void
    {
        $this->actingAs($this->staff());
        $entry = EvolutionCatalog::factory()->producing(EvolutionRecordType::TRAINING)->createQuietly([
            'name' => 'Land Navigation',
            'objective' => 'Navigate between four points at night.',
        ]);

        Livewire::test(CreateEvolution::class)
            ->fillForm(['evolution_catalog_id' => $entry->getKey()])
            ->assertFormSet([
                'name' => 'Land Navigation',
                'objective' => 'Navigate between four points at night.',
                'record_type' => EvolutionRecordType::TRAINING,
            ]);
    }

    public function test_a_leader_is_offered_only_their_unit_and_its_sub_units(): void
    {
        $this->actingAs($this->member($this->company, $this->commander));

        $this->assertEqualsCanonicalizing(
            [$this->company->getKey(), $this->platoon->getKey()],
            array_keys(EvolutionForm::unitOptions()),
        );
    }

    public function test_staff_are_offered_every_unit(): void
    {
        $this->actingAs($this->staff());

        $offered = array_keys(EvolutionForm::unitOptions());

        $this->assertContains($this->battalion->getKey(), $offered);
        $this->assertContains($this->otherCompany->getKey(), $offered);
    }

    public function test_a_leader_cannot_schedule_for_a_unit_outside_their_command(): void
    {
        $this->actingAs($this->member($this->company, $this->commander));

        Livewire::test(CreateEvolution::class)
            ->fillForm([
                'name' => 'Range Day',
                'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
                'units' => [$this->otherCompany->getKey()],
            ])
            ->call('create')
            ->assertHasFormErrors(['units.0']);

        $this->assertDatabaseCount('evolutions', 0);
        $this->assertDatabaseMissing('events', ['name' => 'Range Day']);
    }

    public function test_members_who_lead_no_unit_cannot_open_the_scheduling_form(): void
    {
        $this->actingAs($this->member($this->platoon, $this->rifleman));

        Livewire::test(CreateEvolution::class)->assertForbidden();
    }

    public function test_a_member_of_a_participating_unit_can_view_but_not_edit_the_evolution(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($this->member($this->platoon, $this->rifleman));

        Livewire::test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->assertOk()
            ->assertActionHidden('edit');
        Livewire::test(EditEvolution::class, ['record' => $evolution->getKey()])->assertForbidden();
    }

    public function test_the_evolution_page_shows_its_event_units_and_expected_members(): void
    {
        $evolution = Evolution::factory()->forUnits($this->company)->createQuietly();
        $evolution->event->update(['name' => 'Range Day']);
        $this->member($this->company, $this->rifleman);
        $this->member($this->platoon, $this->rifleman);
        $this->actingAs($this->staff());

        Livewire::withQueryParams(['tab' => 'units::data::tab'])
            ->test(ViewEvolution::class, ['record' => $evolution->getKey()])
            ->assertSee('Range Day')
            ->assertSee('Alpha Company')
            ->assertSchemaStateSet(['expected_members' => 2])
            ->assertActionHasUrl('openEvent', EventResource::getUrl('view', ['record' => $evolution->event_id]));
    }

    public function test_rescheduling_from_the_evolution_moves_its_event(): void
    {
        $leader = $this->member($this->company, $this->commander);
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        $this->actingAs($leader);

        Livewire::test(EditEvolution::class, ['record' => $evolution->getKey()])
            ->assertFormSet(['name' => $evolution->event->name, 'units' => [$this->platoon->getKey()]])
            ->fillForm([
                'name' => 'Night Range',
                'starts' => '2027-02-01 19:00:00',
                'ends' => '2027-02-01 21:00:00',
                'units' => [$this->company->getKey()],
                'report_mode' => EvolutionReportMode::NONE,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $evolution->refresh();

        $this->assertSame('Night Range', $evolution->event->name);
        $this->assertSame('2027-02-01 19:00:00', $evolution->event->starts->toDateTimeString());
        $this->assertSame(EvolutionReportMode::NONE, $evolution->report_mode);
        $this->assertSame([$this->company->getKey()], $evolution->units->modelKeys());
    }

    public function test_the_record_produced_is_locked_once_a_report_is_submitted(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly([
            'record_type' => EvolutionRecordType::TRAINING,
            'record_text' => 'As submitted.',
        ]);
        AfterActionReport::factory()->for($evolution)->forUnit($this->platoon)->submitted()->createQuietly();
        $this->actingAs($this->member($this->company, $this->commander));

        Livewire::test(EditEvolution::class, ['record' => $evolution->getKey()])
            ->assertFormFieldDisabled('record_type')
            ->assertFormFieldDisabled('record_text')
            ->assertSee('Set by the first report submitted for this evolution.')
            ->fillForm(['objective' => 'A new objective.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $evolution->refresh();

        $this->assertSame('A new objective.', $evolution->objective);
        $this->assertSame(EvolutionRecordType::TRAINING, $evolution->record_type);
        $this->assertSame('As submitted.', $evolution->record_text);
    }

    public function test_the_record_produced_can_be_edited_before_a_report_is_submitted(): void
    {
        $evolution = Evolution::factory()->forUnits($this->platoon)->createQuietly();
        AfterActionReport::factory()->for($evolution)->forUnit($this->platoon)->createQuietly();
        $this->actingAs($this->member($this->company, $this->commander));

        Livewire::test(EditEvolution::class, ['record' => $evolution->getKey()])
            ->assertFormFieldEnabled('record_type');
    }

    public function test_the_admin_role_is_seeded_with_the_evolution_permissions(): void
    {
        $role = Role::query()->where('name', Utils::getSuperAdminName())->sole();

        $this->assertTrue($role->hasAllPermissions([
            'view_any_evolution',
            'view_evolution',
            'create_evolution',
            'update_evolution',
            'delete_evolution',
        ]));
    }

    private function actor(string $actor): User
    {
        return match ($actor) {
            'unit leader' => $this->member($this->platoon, $this->commander),
            'parent leader' => $this->member($this->company, $this->commander),
            'unrelated leader' => $this->member($this->otherCompany, $this->commander),
            'staff' => $this->staff(),
            'member' => $this->member($this->platoon, $this->rifleman),
            'outsider' => $this->member($this->otherCompany, $this->rifleman),
        };
    }
}
