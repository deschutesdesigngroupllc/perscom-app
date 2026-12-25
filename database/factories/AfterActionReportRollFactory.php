<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\RollState;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AfterActionReportRoll>
 */
class AfterActionReportRollFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'after_action_report_id' => AfterActionReport::factory(),
            'user_id' => User::factory(),
            'state' => RollState::PRESENT,
        ];
    }
}
