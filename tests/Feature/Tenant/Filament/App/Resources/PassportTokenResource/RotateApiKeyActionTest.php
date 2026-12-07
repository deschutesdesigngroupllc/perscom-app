<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\PassportTokenResource;

use App\Actions\Passport\CreatePersonalAccessToken;
use App\Filament\App\Resources\PassportTokenResource;
use App\Filament\App\Resources\PassportTokenResource\Pages\ListPassportTokens;
use App\Models\PassportToken;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;

class RotateApiKeyActionTest extends TenantTestCase
{
    public function test_an_admin_can_rotate_a_key_from_the_table(): void
    {
        $admin = User::factory()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);

        /** @var PassportToken $key */
        $key = CreatePersonalAccessToken::handle($admin, 'Forum bridge', ['view:user'])->getToken();

        $component = Livewire::test(ListPassportTokens::class)
            ->mountAction(TestAction::make('rotate')->table($key))
            ->assertMountedActionModalSee('Rotate API Key')
            ->callMountedAction()
            ->assertNotified('The API key has been rotated.');

        /** @var PassportToken $replacement */
        $replacement = PassportToken::query()->where('revoked', false)->where('name', 'Forum bridge')->sole();

        $component->assertRedirect(PassportTokenResource::getUrl('view', ['record' => $replacement]));
        $this->assertTrue($key->refresh()->revoked);
        $this->assertSame(['view:user'], $replacement->scopes);
    }

    public function test_the_action_is_hidden_without_api_key_permissions(): void
    {
        $member = User::factory()->createQuietly();
        $member->givePermissionTo(['view_any_passport_token', 'view_passport_token']);
        $this->actingAs($member);

        /** @var PassportToken $key */
        $key = CreatePersonalAccessToken::handle($member, 'Read only', ['view:user'])->getToken();

        Livewire::test(ListPassportTokens::class)
            ->assertActionHidden(TestAction::make('rotate')->table($key));
    }

    public function test_the_action_is_hidden_for_a_revoked_key(): void
    {
        $admin = User::factory()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);

        /** @var PassportToken $key */
        $key = CreatePersonalAccessToken::handle($admin, 'Old bridge', ['view:user'])->getToken();
        $key->revoke();

        Livewire::test(ListPassportTokens::class)
            ->assertActionHidden(TestAction::make('rotate')->table($key));
    }

    public function test_an_admin_rotating_another_members_key_gives_the_replacement_to_that_member(): void
    {
        $admin = User::factory()->createQuietly();
        $admin->assignRole(Utils::getSuperAdminName());
        $this->actingAs($admin);

        $owner = User::factory()->unassigned()->createQuietly();

        /** @var PassportToken $key */
        $key = CreatePersonalAccessToken::handle($owner, 'Website', ['view:user'])->getToken();

        Livewire::test(ListPassportTokens::class)
            ->callAction(TestAction::make('rotate')->table($key))
            ->assertNotified('The API key has been rotated.');

        /** @var PassportToken $replacement */
        $replacement = PassportToken::query()->where('revoked', false)->where('name', 'Website')->sole();

        $this->assertSame($owner->getKey(), $replacement->user_id);
        $this->assertTrue($key->refresh()->revoked);
    }
}
