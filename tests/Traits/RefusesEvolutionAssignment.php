<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Models\Evolution;

use function sprintf;

trait RefusesEvolutionAssignment
{
    public function test_a_new_record_cannot_be_linked_to_an_evolution(): void
    {
        $evolution = Evolution::factory()->createQuietly();

        $response = $this->withToken($this->apiKey($this->scopes()['store']))
            ->postJson('/'.$this->endpoint(), [...$this->storeData(), 'evolution_id' => $evolution->getKey()])
            ->assertSuccessful();

        $this->assertDatabaseHas($this->getTable($this->model()), [
            'id' => $response->json('data.id'),
            'evolution_id' => null,
        ]);
    }

    public function test_an_existing_record_cannot_be_linked_to_an_evolution(): void
    {
        $evolution = Evolution::factory()->createQuietly();

        $this->withToken($this->apiKey($this->scopes()['update']))
            ->patchJson(
                sprintf('/%s/%s', $this->endpoint(), $this->factory->getKey()),
                [...$this->updateData(), 'evolution_id' => $evolution->getKey()],
            )
            ->assertSuccessful();

        $this->assertDatabaseHas($this->getTable($this->model()), [
            'id' => $this->factory->getKey(),
            'evolution_id' => null,
        ]);
    }
}
