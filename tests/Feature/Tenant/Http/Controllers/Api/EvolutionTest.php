<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Http\Controllers\Api\Evolutions\EvolutionsController;
use App\Models\AfterActionReport;
use App\Models\Calendar;
use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Evolution;
use App\Models\EvolutionCatalog;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Arr;
use Tests\Traits\BuildsChainOfCommand;

use function sprintf;

class EvolutionTest extends ApiResourceTestCase
{
    use BuildsChainOfCommand;

    protected ?Calendar $calendar = null;

    public function beforeAssertDatabaseHas(array &$data): void
    {
        Arr::forget($data, ['name', 'calendar_id', 'starts', 'ends', 'location']);
    }

    public function endpoint(): string
    {
        return 'evolutions';
    }

    public function controller(): string
    {
        return EvolutionsController::class;
    }

    public function model(): string
    {
        return Evolution::class;
    }

    /**
     * @return Factory<Evolution>
     */
    public function factory(): Factory
    {
        return Evolution::factory();
    }

    /**
     * @return string[]
     */
    public function scopes(): array
    {
        return [
            'index' => 'view:evolution',
            'show' => 'view:evolution',
            'store' => 'create:evolution',
            'update' => 'update:evolution',
            'delete' => 'delete:evolution',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function storeData(): array
    {
        return [
            'name' => 'Range Day',
            'calendar_id' => ($this->calendar ??= Calendar::factory()->createQuietly())->getKey(),
            'starts' => '2027-01-10 18:00:00',
            'ends' => '2027-01-10 20:00:00',
            'location' => 'Range 4',
            'objective' => 'Qualify every member on the service rifle.',
            'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION->value,
            'record_type' => EvolutionRecordType::TRAINING->value,
            'record_text' => 'Qualified on the service rifle.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateData(): array
    {
        return [
            'objective' => 'Requalify every member on the service rifle.',
            'report_mode' => EvolutionReportMode::WHOLE_EVOLUTION->value,
        ];
    }

    public function test_scheduling_creates_the_event_the_evolution_decorates(): void
    {
        $calendar = Calendar::factory()->createQuietly();

        $response = $this->withToken($this->apiKey('create:evolution'))
            ->postJson('/evolutions?include=event', [
                'name' => 'Range Day',
                'calendar_id' => $calendar->getKey(),
                'starts' => '2027-01-10 18:00:00',
                'ends' => '2027-01-10 20:00:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.event.name', 'Range Day')
            ->assertJsonPath('data.report_mode', EvolutionReportMode::PER_UNIT->value);

        $this->assertDatabaseHas('events', [
            'id' => $response->json('data.event_id'),
            'name' => 'Range Day',
            'calendar_id' => $calendar->getKey(),
            'starts' => '2027-01-10 18:00:00',
            'ends' => '2027-01-10 20:00:00',
        ]);
    }

    public function test_scheduling_from_a_catalog_entry_needs_no_name(): void
    {
        $entry = EvolutionCatalog::factory()->producing(EvolutionRecordType::COMBAT)->createQuietly([
            'name' => 'Night Patrol',
            'default_duration_minutes' => 120,
        ]);

        $this->withToken($this->apiKey('create:evolution'))
            ->postJson('/evolutions?include=event,catalogEntry', [
                'evolution_catalog_id' => $entry->getKey(),
                'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
                'starts' => '2027-01-10 18:00:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.event.name', 'Night Patrol')
            ->assertJsonPath('data.catalog_entry.id', $entry->getKey())
            ->assertJsonPath('data.record_type', EvolutionRecordType::COMBAT->value);

        $this->assertDatabaseHas('events', ['name' => 'Night Patrol', 'ends' => '2027-01-10 20:00:00']);
    }

    public function test_a_staff_members_key_can_schedule_for_any_unit(): void
    {
        $this->buildChainOfCommand();

        $response = $this->withToken($this->apiKey('create:evolution', $this->staff()))
            ->postJson('/evolutions?include=units', [
                'name' => 'Range Day',
                'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
                'starts' => '2027-01-10 18:00:00',
                'units' => [$this->company->getKey()],
            ])
            ->assertCreated()
            ->assertJsonPath('data.units.0.id', $this->company->getKey());

        $this->assertDatabaseHas('evolutions_units', [
            'evolution_id' => $response->json('data.id'),
            'unit_id' => $this->company->getKey(),
        ]);
    }

    public function test_a_key_is_refused_a_unit_its_member_cannot_act_for(): void
    {
        $this->buildChainOfCommand();
        $leader = $this->member($this->company, $this->commander);

        $this->withToken($this->apiKey('create:evolution', $leader))
            ->postJson('/evolutions', [
                'name' => 'Range Day',
                'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
                'starts' => '2027-01-10 18:00:00',
                'units' => [$this->otherCompany->getKey()],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.type', 'EvolutionAuthorityException');

        $this->assertDatabaseMissing('events', ['name' => 'Range Day']);
    }

    public function test_updating_can_replace_the_participating_units(): void
    {
        $this->buildChainOfCommand();
        $evolution = Evolution::factory()->forUnits($this->company)->createQuietly();

        $this->withToken($this->apiKey('update:evolution', $this->staff()))
            ->patchJson(sprintf('/evolutions/%s', $evolution->getKey()), ['units' => [$this->platoon->getKey()]])
            ->assertSuccessful();

        $this->assertSame([$this->platoon->getKey()], $evolution->refresh()->units->modelKeys());
    }

    public function test_the_record_produced_cannot_be_changed_once_a_report_is_submitted(): void
    {
        $evolution = Evolution::factory()->createQuietly(['record_type' => EvolutionRecordType::TRAINING]);
        AfterActionReport::factory()->for($evolution)->submitted()->createQuietly();

        $this->withToken($this->apiKey('update:evolution'))
            ->patchJson(sprintf('/evolutions/%s', $evolution->getKey()), [
                'record_type' => EvolutionRecordType::COMBAT->value,
                'record_text' => 'Changed.',
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => ['record_type', 'record_text']]]);

        $this->assertSame(EvolutionRecordType::TRAINING, $evolution->refresh()->record_type);
    }

    public function test_the_record_produced_can_be_changed_while_its_report_is_a_draft(): void
    {
        $evolution = Evolution::factory()->createQuietly(['record_type' => EvolutionRecordType::TRAINING]);
        AfterActionReport::factory()->for($evolution)->createQuietly();

        $this->withToken($this->apiKey('update:evolution'))
            ->patchJson(sprintf('/evolutions/%s', $evolution->getKey()), [
                'record_type' => EvolutionRecordType::COMBAT->value,
            ])
            ->assertSuccessful();

        $this->assertSame(EvolutionRecordType::COMBAT, $evolution->refresh()->record_type);
    }

    public function test_an_evolution_includes_its_event_units_and_catalog_entry(): void
    {
        $this->buildChainOfCommand();
        $entry = EvolutionCatalog::factory()->createQuietly();
        $evolution = Evolution::factory()->fromCatalog($entry)->forUnits($this->company)->createQuietly();

        $this->withToken($this->apiKey('view:evolution'))
            ->getJson(sprintf('/evolutions/%s?include=event,units,catalogEntry', $evolution->getKey()))
            ->assertSuccessful()
            ->assertJsonPath('data.event.id', $evolution->event_id)
            ->assertJsonPath('data.units.0.id', $this->company->getKey())
            ->assertJsonPath('data.catalog_entry.id', $entry->getKey());
    }

    public function test_an_evolution_can_be_scheduled_to_need_no_report(): void
    {
        $this->withToken($this->apiKey('create:evolution'))
            ->postJson('/evolutions', [
                'name' => 'Weekly Formation',
                'calendar_id' => Calendar::factory()->createQuietly()->getKey(),
                'starts' => '2027-01-10 18:00:00',
                'report_mode' => EvolutionReportMode::NONE->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.report_mode', EvolutionReportMode::NONE->value);
    }

    public function test_an_unknown_report_mode_is_rejected(): void
    {
        $this->withToken($this->apiKey('update:evolution'))
            ->patchJson(sprintf('/evolutions/%s', $this->factory->getKey()), ['report_mode' => 'per_member'])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => ['report_mode']]]);
    }
}
