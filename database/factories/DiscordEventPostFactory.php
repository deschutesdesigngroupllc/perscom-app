<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscordEventPost;
use App\Models\Event;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordEventPost>
 */
class DiscordEventPostFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $starts = now()->addDay()->startOfHour();

        return [
            'event_id' => Event::factory(),
            'starts' => $starts,
            'ends' => $starts->copy()->addHour(),
            'channel_id' => (string) $this->faker->unique()->randomNumber(9),
            'message_id' => (string) $this->faker->unique()->randomNumber(9),
        ];
    }
}
