<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources;

use App\Filament\App\Resources\AssignmentRecordResource\Pages\CreateAssignmentRecord;
use App\Filament\App\Resources\AwardRecordResource\Pages\CreateAwardRecord;
use App\Filament\App\Resources\CombatRecordResource\Pages\CreateCombatRecord;
use App\Filament\App\Resources\QualificationRecordResource\Pages\CreateQualificationRecord;
use App\Filament\App\Resources\RankRecordResource\Pages\CreateRankRecord;
use App\Filament\App\Resources\ServiceRecordResource\Pages\CreateServiceRecord;
use App\Filament\App\Resources\TrainingRecordResource\Pages\CreateTrainingRecord;
use App\Filament\Forms\Components\MemberSelect;
use App\Models\Enums\RankRecordType;
use App\Models\Rank;
use App\Models\Unit;
use App\Models\User;
use Generator;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class RecordCreateMemberSelectionTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsSuperAdmin();
    }

    /**
     * Yield every record create page.
     *
     * @return Generator<string, array{0: class-string}>
     */
    public static function recordCreatePages(): Generator
    {
        yield 'rank' => [CreateRankRecord::class];
        yield 'award' => [CreateAwardRecord::class];
        yield 'combat' => [CreateCombatRecord::class];
        yield 'service' => [CreateServiceRecord::class];
        yield 'training' => [CreateTrainingRecord::class];
        yield 'assignment' => [CreateAssignmentRecord::class];
        yield 'qualification' => [CreateQualificationRecord::class];
    }

    public function test_rank_record_keeps_selected_members_after_another_field_changes(): void
    {
        $rank = Rank::factory()->createQuietly(['abbreviation' => 'SGT']);
        $unit = Unit::factory()->createQuietly(['name' => 'Alpha Company']);
        $members = User::factory()->count(2)->createQuietly([
            'rank_id' => $rank->getKey(),
            'unit_id' => $unit->getKey(),
        ]);
        $ids = $members->pluck('id')->all();
        $labels = $members->map(
            fn (User $member): string => MemberSelect::memberLabel($member->fresh(['rank', 'unit'])),
        );

        $component = Livewire::test(CreateRankRecord::class)
            ->fillForm(['user_id' => $ids])
            ->assertSchemaStateSet(['user_id' => $ids]);

        $this->assertMemberLabelsVisible($component, $labels);

        $component
            ->fillForm(['rank_id' => $rank->getKey()])
            ->assertSchemaStateSet([
                'user_id' => $ids,
                'rank_id' => $rank->getKey(),
            ]);

        $this->assertMemberLabelsVisible($component, $labels);

        $component
            ->fillForm(['type' => RankRecordType::DEMOTION->value])
            ->assertSchemaStateSet(['user_id' => $ids]);

        $this->assertMemberLabelsVisible($component, $labels);
    }

    public function test_rank_record_keeps_selected_members_when_the_fields_tab_is_opened(): void
    {
        $members = User::factory()->count(2)->createQuietly();
        $ids = $members->pluck('id')->all();

        Livewire::withQueryParams(['tab' => 'fields'])
            ->test(CreateRankRecord::class)
            ->fillForm(['user_id' => $ids])
            ->set('data.text', 'Opened another tab')
            ->assertSchemaStateSet(['user_id' => $ids]);
    }

    /**
     * Keep URL-prefilled members after another field changes.
     *
     * @param  class-string  $page
     */
    #[DataProvider('recordCreatePages')]
    public function test_record_create_pages_keep_url_prefilled_members_after_another_field_changes(string $page): void
    {
        $members = User::factory()->count(2)->createQuietly();
        $ids = $members->pluck('id')->all();

        Livewire::withQueryParams(['user_id' => $ids])
            ->test($page)
            ->assertSchemaStateSet(['user_id' => $ids])
            ->fillForm(['text' => 'Updated notes'])
            ->assertSchemaStateSet(['user_id' => $ids]);
    }

    public function test_rank_record_keeps_a_changed_member_selection_after_url_prefill(): void
    {
        $original = User::factory()->count(2)->createQuietly();
        $replacement = User::factory()->createQuietly();
        $rank = Rank::factory()->createQuietly();

        Livewire::withQueryParams(['user_id' => $original->pluck('id')->all()])
            ->test(CreateRankRecord::class)
            ->assertSchemaStateSet(['user_id' => $original->pluck('id')->all()])
            ->fillForm([
                'user_id' => [$replacement->getKey()],
                'rank_id' => $rank->getKey(),
            ])
            ->assertSchemaStateSet([
                'user_id' => [$replacement->getKey()],
                'rank_id' => $rank->getKey(),
            ]);
    }

    /**
     * Keep selected members after a re-render.
     *
     * @param  class-string  $page
     */
    #[DataProvider('recordCreatePages')]
    public function test_record_create_pages_keep_selected_members_after_a_re_render(string $page): void
    {
        $members = User::factory()->count(2)->createQuietly();
        $ids = $members->pluck('id')->all();

        Livewire::test($page)
            ->fillForm(['user_id' => $ids])
            ->assertSchemaStateSet(['user_id' => $ids])
            ->fillForm(['text' => 'Updated notes'])
            ->assertSchemaStateSet(['user_id' => $ids]);
    }

    /**
     * Assert each selected member label is visible.
     *
     * @param  iterable<int, string>  $labels
     */
    private function assertMemberLabelsVisible(Testable $component, iterable $labels): void
    {
        foreach ($labels as $label) {
            $component->assertSee($label);
        }
    }
}
