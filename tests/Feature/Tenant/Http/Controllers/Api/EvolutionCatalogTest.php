<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Http\Controllers\Api\EvolutionCatalog\EvolutionCatalogController;
use App\Models\Competency;
use App\Models\Credential;
use App\Models\Enums\EvolutionRecordType;
use App\Models\EvolutionCatalog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

use function sprintf;

class EvolutionCatalogTest extends ApiResourceTestCase
{
    public function endpoint(): string
    {
        return 'evolution-catalog';
    }

    public function controller(): string
    {
        return EvolutionCatalogController::class;
    }

    public function model(): string
    {
        return EvolutionCatalog::class;
    }

    /**
     * @return Factory<EvolutionCatalog>
     */
    public function factory(): Factory
    {
        return EvolutionCatalog::factory();
    }

    /**
     * @return string[]
     */
    public function scopes(): array
    {
        return [
            'index' => 'view:evolutioncatalog',
            'show' => 'view:evolutioncatalog',
            'store' => 'create:evolutioncatalog',
            'update' => 'update:evolutioncatalog',
            'delete' => 'delete:evolutioncatalog',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function storeData(): array
    {
        return [
            'name' => 'Land Navigation',
            'description' => $this->faker->sentence(),
            'objective' => 'Navigate between four points at night.',
            'default_duration_minutes' => 120,
            'record_type' => EvolutionRecordType::TRAINING->value,
            'record_text' => 'Completed land navigation.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateData(): array
    {
        return [
            'name' => 'Night Land Navigation',
            'record_type' => EvolutionRecordType::COMBAT->value,
        ];
    }

    public function test_an_entry_produces_no_record_unless_one_is_named(): void
    {
        $this->withToken($this->apiKey('create:evolutioncatalog'))
            ->postJson('/evolution-catalog', ['name' => 'Weekly Formation'])
            ->assertSuccessful()
            ->assertJsonPath('data.record_type', EvolutionRecordType::NONE->value);
    }

    public function test_an_unknown_record_type_is_rejected(): void
    {
        $this->withToken($this->apiKey('create:evolutioncatalog'))
            ->postJson('/evolution-catalog', ['name' => 'Weekly Formation', 'record_type' => 'award'])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => ['record_type']]]);
    }

    public function test_an_entry_includes_the_competencies_and_credentials_it_grants(): void
    {
        $competency = Competency::factory()->createQuietly();
        $credential = Credential::factory()->createQuietly();
        $entry = EvolutionCatalog::query()->sole();
        $entry->competencies()->attach($competency);
        $entry->credentials()->attach($credential);

        $this->withToken($this->apiKey('view:evolutioncatalog'))
            ->getJson(sprintf('/evolution-catalog/%s?include=competencies,credentials', $entry->getKey()))
            ->assertSuccessful()
            ->assertJsonPath('data.competencies.0.id', $competency->getKey())
            ->assertJsonPath('data.credentials.0.id', $credential->getKey());
    }

    public function test_a_competency_can_be_attached_to_an_entry(): void
    {
        $competency = Competency::factory()->createQuietly();

        $member = User::factory()->createQuietly()->syncRoles([])->givePermissionTo('view_competency');

        $this->withToken($this->apiKey('update:evolutioncatalog', $member))
            ->postJson(
                sprintf('/evolution-catalog/%s/competencies/attach', $this->factory->getKey()),
                ['resources' => [$competency->getKey()]],
            )
            ->assertSuccessful();

        $this->assertDatabaseHas('evolution_catalog_competencies', [
            'evolution_catalog_id' => $this->factory->getKey(),
            'competency_id' => $competency->getKey(),
        ]);
    }

    public function test_a_credential_can_be_attached_to_an_entry(): void
    {
        $credential = Credential::factory()->createQuietly();

        $member = User::factory()->createQuietly()->syncRoles([])->givePermissionTo('view_credential');

        $this->withToken($this->apiKey('update:evolutioncatalog', $member))
            ->postJson(
                sprintf('/evolution-catalog/%s/credentials/attach', $this->factory->getKey()),
                ['resources' => [$credential->getKey()]],
            )
            ->assertSuccessful();

        $this->assertDatabaseHas('evolution_catalog_credentials', [
            'evolution_catalog_id' => $this->factory->getKey(),
            'credential_id' => $credential->getKey(),
        ]);
    }
}
