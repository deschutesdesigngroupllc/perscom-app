<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AfterActionReport;
use App\Models\AfterActionReportAmendment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AfterActionReportAmendment>
 */
class AfterActionReportAmendmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'after_action_report_id' => AfterActionReport::factory()->submitted(),
            'user_id' => User::factory(),
            'changeset' => ['sections' => ['summary'], 'roll' => []],
        ];
    }
}
