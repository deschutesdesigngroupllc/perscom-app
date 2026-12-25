<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Models\Form;
use App\Models\Submission;
use App\Models\User;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;

use function sprintf;

class SubmissionDiscordSenderTest extends ApiTestCase
{
    public static function senderFields(): Generator
    {
        yield 'account id' => ['discord_sender_id'];
        yield 'account name' => ['discord_sender_name'];
    }

    #[DataProvider('senderFields')]
    public function test_a_client_cannot_choose_the_sender_of_a_new_submission(string $field): void
    {
        $submission = [
            'form_id' => Form::factory()->createQuietly()->getKey(),
            'user_id' => User::factory()->createQuietly()->getKey(),
            $field => 'someone-else',
        ];
        $token = $this->apiKey('create:submission');

        $this->withToken($token)
            ->postJson('/submissions', $submission)
            ->assertJsonValidationErrorFor($field, 'error.errors');
        $this->withToken($token)
            ->postJson('/submissions/batch', ['resources' => [$submission]])
            ->assertJsonValidationErrorFor(sprintf('resources.0.%s', $field), 'error.errors');

        $this->assertDatabaseEmpty('submissions');
    }

    #[DataProvider('senderFields')]
    public function test_a_client_cannot_change_the_sender_of_a_submission(string $field): void
    {
        $submission = Submission::factory()->createQuietly();
        $token = $this->apiKey('update:submission');

        $this->withToken($token)
            ->patchJson(sprintf('/submissions/%d', $submission->getKey()), [$field => 'someone-else'])
            ->assertJsonValidationErrorFor($field, 'error.errors');
        $this->withToken($token)
            ->patchJson('/submissions/batch', ['resources' => [$submission->getKey() => [$field => 'someone-else']]])
            ->assertJsonValidationErrorFor(sprintf('resources.%d.%s', $submission->getKey(), $field), 'error.errors');

        $this->assertNull($submission->fresh()->getAttribute($field));
    }
}
