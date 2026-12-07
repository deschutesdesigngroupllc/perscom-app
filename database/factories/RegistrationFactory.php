<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enums\OrganizationType;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Registration>
 */
class RegistrationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization' => $this->faker->unique()->company(),
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'subdomain' => null,
            'organization_type' => $this->faker->randomElement(OrganizationType::cases()),
        ];
    }

    /**
     * Mark the registration verified, as if its organization had been created.
     */
    public function verified(): static
    {
        return $this->state(fn (): array => [
            'verified_at' => now(),
        ]);
    }
}
