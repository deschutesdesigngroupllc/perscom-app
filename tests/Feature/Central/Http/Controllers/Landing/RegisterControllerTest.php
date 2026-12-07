<?php

declare(strict_types=1);

namespace Tests\Feature\Central\Http\Controllers\Landing;

use App\Http\Middleware\EnabledInEnvironment;
use App\Models\Registration;
use App\Notifications\Tenant\RegistrationVerificationRequired;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Central\CentralTestCase;

class RegisterControllerTest extends CentralTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.cloudflare.turnstile.site_key' => null]);

        $this->withoutMiddleware([EnabledInEnvironment::class, ThrottleRequests::class]);
    }

    public function test_signing_up_creates_a_pending_registration_and_sends_the_verification(): void
    {
        Notification::fake();

        $this->post(route('web.register.store'), $this->payload(['email' => 'new@example.test']))
            ->assertRedirect();

        $registration = Registration::query()->where('email', 'new@example.test')->sole();

        $this->assertNull($registration->verified_at);
        Notification::assertSentTo($registration, RegistrationVerificationRequired::class);
    }

    public function test_signing_up_again_after_the_organization_was_deleted_starts_a_new_registration(): void
    {
        Notification::fake();

        $previous = Registration::factory()->verified()->createQuietly([
            'email' => 'founder@example.test',
            'organization' => 'Old Organization',
            'tenant_id' => null,
        ]);

        $this->post(route('web.register.store'), $this->payload([
            'email' => 'founder@example.test',
            'organization' => 'New Organization',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $registration = Registration::query()->where('email', 'founder@example.test')->sole();

        $this->assertTrue($registration->is($previous));
        $this->assertSame('New Organization', $registration->organization);
        $this->assertNull($registration->verified_at);
        $this->assertNull($registration->tenant_id);
        Notification::assertSentTo($registration, RegistrationVerificationRequired::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return [
            'organization' => 'Test Organization '.fake()->unique()->numerify('####'),
            'name' => 'Jordan Reyes',
            'email' => fake()->unique()->safeEmail(),
            'privacy' => true,
            ...$overrides,
        ];
    }
}
