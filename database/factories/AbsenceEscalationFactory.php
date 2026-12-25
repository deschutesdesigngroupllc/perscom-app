<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AbsenceEscalation;
use App\Models\AfterActionReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AbsenceEscalation>
 */
class AbsenceEscalationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'after_action_report_id' => AfterActionReport::factory()->submitted(),
            'consecutive_absences' => 3,
        ];
    }
}
