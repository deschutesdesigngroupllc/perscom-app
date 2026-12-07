<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Http\Controllers\Api\Users\UsersController;
use App\Models\RankRecord;
use App\Models\TrainingRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

use function sprintf;

class UserTest extends ApiResourceTestCase
{
    public int $expectedIndexCount = 3;

    public function endpoint(): string
    {
        return 'users';
    }

    public function controller(): string
    {
        return UsersController::class;
    }

    public function model(): string
    {
        return User::class;
    }

    /**
     * @return Factory<User>
     */
    public function factory(): Factory
    {
        return User::factory();
    }

    /**
     * @return string[]
     */
    public function scopes(): array
    {
        return [
            'index' => 'view:user',
            'show' => 'view:user',
            'store' => 'create:user',
            'update' => 'update:user',
            'delete' => 'delete:user',
        ];
    }

    /**
     * @return string[]
     */
    public function storeData(): array
    {
        return [
            'name' => 'Test User',
            'email' => $this->faker->email(),
        ];
    }

    /**
     * @return string[]
     */
    public function updateData(): array
    {
        return [
            'name' => $this->faker->name(),
        ];
    }

    public function test_member_training_records_endpoint_lists_training_records(): void
    {
        $member = User::factory()->createQuietly();
        $trainingRecord = TrainingRecord::factory()->for($member)->createQuietly();
        RankRecord::factory()->for($member)->createQuietly();

        $this->withToken($this->apiKey(['view:user', 'view:trainingrecord']))
            ->getJson(sprintf('/users/%d/training-records', $member->getKey()))
            ->assertSuccessful()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $trainingRecord->getKey())
            ->assertJsonStructure(['data' => [['instructor_id', 'event_id']]]);
    }
}
