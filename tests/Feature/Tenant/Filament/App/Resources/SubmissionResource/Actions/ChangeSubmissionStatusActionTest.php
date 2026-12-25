<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\SubmissionResource\Actions;

use App\Filament\App\Resources\SubmissionResource\Pages\ViewSubmission;
use App\Jobs\Tenant\SendDiscordSubmissionDecision;
use App\Models\Form;
use App\Models\Status;
use App\Models\Submission;
use App\Models\User;
use App\Services\DiscordFormService;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class ChangeSubmissionStatusActionTest extends TenantTestCase
{
    use ConfiguresDiscord;

    protected Submission $submission;

    protected Status $approved;

    protected Status $declined;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->createQuietly(['name' => 'Jane Doe']);
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);

        $form = Form::factory()->createQuietly();
        $this->approved = Status::factory()->createQuietly(['name' => 'Approved']);
        $this->declined = Status::factory()->createQuietly(['name' => 'Declined']);
        $this->submission = Submission::factory()->createQuietly(['form_id' => $form->getKey()]);
        $this->connectDiscord(['forms' => [[
            'form_id' => $form->getKey(),
            'channel' => 'review-1',
            'approved_status' => $this->approved->getKey(),
            'declined_status' => $this->declined->getKey(),
        ]]]);
    }

    public function test_approving_in_perscom_sends_the_decision(): void
    {
        Queue::fake();

        $this->changeStatus($this->approved);

        Queue::assertPushed(
            SendDiscordSubmissionDecision::class,
            fn (SendDiscordSubmissionDecision $job): bool => $job->approved
                && $job->submission->is($this->submission),
        );
    }

    public function test_only_a_changed_decision_is_sent(): void
    {
        Queue::fake();

        $this->changeStatus(Status::factory()->createQuietly());
        $this->changeStatus($this->approved);
        $this->changeStatus($this->approved);
        $this->changeStatus($this->declined);

        $this->assertSame([true, false], Queue::pushed(SendDiscordSubmissionDecision::class)
            ->map(fn (SendDiscordSubmissionDecision $job): bool => $job->approved)
            ->all());
    }

    public function test_deciding_in_perscom_redraws_the_review_post(): void
    {
        Queue::fake();
        Http::fake(['discord.com/api/channels/*' => Http::response(['id' => 'message-1'])]);
        DiscordFormService::postForReview($this->submission);

        $this->changeStatus($this->declined);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && Str::endsWith($request->url(), 'channels/review-1/messages/message-1')
            && Str::startsWith(
                (string) collect(data_get($request->data(), 'embeds.0.fields'))
                    ->pluck('value', 'name')
                    ->get('Decision'),
                'Declined by ',
            )
            && data_get($request->data(), 'components.0.components.*.label') === ['Open in PERSCOM']);
    }

    protected function changeStatus(Status $status): void
    {
        Livewire::test(ViewSubmission::class, ['record' => $this->submission->getKey()])
            ->callAction('changeStatus', ['status_id' => $status->getKey(), 'text' => null])
            ->assertHasNoActionErrors();
    }
}
