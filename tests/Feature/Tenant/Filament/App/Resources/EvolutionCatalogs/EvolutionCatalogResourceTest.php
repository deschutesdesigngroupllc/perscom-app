<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\EvolutionCatalogs;

use App\Filament\App\Resources\EvolutionCatalogs\Pages\CreateEvolutionCatalog;
use App\Filament\App\Resources\EvolutionCatalogs\Pages\ListEvolutionCatalogs;
use App\Models\Competency;
use App\Models\Credential;
use App\Models\Enums\EvolutionRecordType;
use App\Models\EvolutionCatalog;
use App\Models\Role;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class EvolutionCatalogResourceTest extends TenantTestCase
{
    /**
     * @return Generator<string, array{class-string}>
     */
    public static function pages(): Generator
    {
        yield 'the list' => [ListEvolutionCatalogs::class];
        yield 'the create page' => [CreateEvolutionCatalog::class];
    }

    public function test_an_administrator_can_create_a_catalog_entry(): void
    {
        $this->actingAsAdministrator();
        $competency = Competency::factory()->createQuietly();
        $credential = Credential::factory()->createQuietly();

        Livewire::test(CreateEvolutionCatalog::class)
            ->fillForm([
                'name' => 'Land Navigation',
                'objective' => 'Navigate between four points at night.',
                'default_duration_minutes' => 120,
                'record_type' => EvolutionRecordType::TRAINING,
                'record_text' => 'Completed land navigation.',
                'competencies' => [$competency->getKey()],
                'credentials' => [$credential->getKey()],
            ])
            ->call('create')
            ->assertHasNoErrors();

        $entry = EvolutionCatalog::query()->where('name', 'Land Navigation')->sole();

        $this->assertSame(120, $entry->default_duration_minutes);
        $this->assertSame(EvolutionRecordType::TRAINING, $entry->record_type);
        $this->assertTrue($entry->competencies->contains($competency));
        $this->assertTrue($entry->credentials->contains($credential));
    }

    public function test_a_new_entry_produces_no_record_by_default(): void
    {
        $this->actingAsAdministrator();

        Livewire::test(CreateEvolutionCatalog::class)
            ->assertFormSet(['record_type' => EvolutionRecordType::NONE])
            ->assertFormFieldHidden('record_text');
    }

    public function test_a_member_granted_the_catalog_permissions_can_create_an_entry(): void
    {
        $this->actingAs(User::factory()->createQuietly()->syncRoles([])->givePermissionTo([
            'view_any_evolution_catalog',
            'create_evolution_catalog',
        ]));

        Livewire::test(CreateEvolutionCatalog::class)
            ->fillForm(['name' => 'Range Day'])
            ->call('create')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('evolution_catalog', ['name' => 'Range Day']);
    }

    /**
     * @param  class-string  $page
     */
    #[DataProvider('pages')]
    public function test_members_without_the_catalog_permission_are_refused(string $page): void
    {
        $this->actingAs(User::factory()->createQuietly());

        Livewire::test($page)->assertForbidden();
    }

    public function test_the_admin_role_is_seeded_with_the_catalog_permissions(): void
    {
        $role = Role::query()->where('name', Utils::getSuperAdminName())->sole();

        $this->assertTrue($role->hasAllPermissions([
            'view_any_evolution_catalog',
            'view_evolution_catalog',
            'create_evolution_catalog',
            'update_evolution_catalog',
            'delete_evolution_catalog',
            'reorder_evolution_catalog',
        ]));
    }

    public function test_entries_are_listed_in_their_set_order(): void
    {
        $this->actingAsAdministrator();
        $second = EvolutionCatalog::factory()->createQuietly(['name' => 'Second']);
        $first = EvolutionCatalog::factory()->createQuietly(['name' => 'First']);
        EvolutionCatalog::setNewOrder([$first->getKey(), $second->getKey()]);

        Livewire::test(ListEvolutionCatalogs::class)
            ->assertCanSeeTableRecords([$first, $second], inOrder: true);
    }

    private function actingAsAdministrator(): void
    {
        $admin = User::factory()->unassigned()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());

        $this->actingAs($admin);
    }
}
