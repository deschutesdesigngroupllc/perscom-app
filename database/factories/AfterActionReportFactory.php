<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\AfterActionReportStatus;
use App\Models\Enums\RollState;
use App\Models\Evolution;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AfterActionReport>
 */
class AfterActionReportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'evolution_id' => Evolution::factory(),
            'objective' => $this->faker->sentence(),
            'summary' => $this->faker->paragraph(),
            'sustain' => $this->faker->sentence(),
            'improve' => $this->faker->sentence(),
            'status' => AfterActionReportStatus::DRAFT,
        ];
    }

    /**
     * File the report for one participating unit.
     */
    public function forUnit(Unit $unit): static
    {
        return $this->state(fn (): array => ['unit_id' => $unit->getKey()]);
    }

    /**
     * Have the report submitted by the given member, or by its author.
     */
    public function submitted(?User $by = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AfterActionReportStatus::SUBMITTED,
            'submitted_by_id' => $by?->getKey() ?? $attributes['author_id'] ?? null,
            'submitted_at' => now(),
        ]);
    }

    /**
     * Have the report marked Reviewed by the given leader.
     */
    public function reviewed(?User $by = null, ?string $comment = null): static
    {
        return $this->submitted()->state(fn (): array => [
            'status' => AfterActionReportStatus::REVIEWED,
            'review_comment' => $comment,
            'reviewed_by_id' => $by?->getKey(),
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Have the report returned for correction by the given leader.
     */
    public function returned(?User $by = null, string $reason = 'The roll is missing a member.'): static
    {
        return $this->submitted()->state(fn (): array => [
            'status' => AfterActionReportStatus::RETURNED,
            'review_comment' => $reason,
            'returned_by_id' => $by?->getKey(),
            'returned_at' => now(),
        ]);
    }

    /**
     * Put the member on the report's roll.
     */
    public function withRoll(User $user, ?RollState $state = RollState::PRESENT): static
    {
        return $this->has(
            AfterActionReportRoll::factory()->state(['user_id' => $user->getKey(), 'state' => $state]),
            'roll',
        );
    }
}
