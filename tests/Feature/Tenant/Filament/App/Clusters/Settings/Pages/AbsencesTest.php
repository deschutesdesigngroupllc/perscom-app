<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Clusters\Settings\Pages;

use App\Filament\App\Clusters\Settings\Pages\Absences;
use App\Models\Status;
use App\Models\User;
use App\Settings\AbsenceSettings;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;

class AbsencesTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('app');
    }

    public function test_follow_up_is_off_until_an_organization_turns_it_on(): void
    {
        $settings = resolve(AbsenceSettings::class);

        $this->assertFalse($settings->notify_absent_member);
        $this->assertNull($settings->threshold());
        $this->assertTrue($settings->notify_leadership);
        $this->assertNull($settings->status_id);
    }

    public function test_an_administrator_can_save_the_settings(): void
    {
        $status = Status::factory()->createQuietly();
        $this->actingAs($this->administrator());

        Livewire::test(Absences::class)
            ->fillForm([
                'notify_absent_member' => true,
                'consecutive_absence_threshold' => 3,
                'notify_leadership' => false,
                'status_id' => $status->getKey(),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = resolve(AbsenceSettings::class);
        $settings->refresh();

        $this->assertTrue($settings->notify_absent_member);
        $this->assertSame(3, $settings->consecutive_absence_threshold);
        $this->assertFalse($settings->notify_leadership);
        $this->assertSame($status->getKey(), $settings->status_id);
    }

    public function test_the_follow_up_fields_stay_hidden_until_a_number_is_set(): void
    {
        $this->actingAs($this->administrator());

        Livewire::test(Absences::class)
            ->assertFormFieldHidden('status_id')
            ->assertFormFieldHidden('notify_leadership')
            ->fillForm(['consecutive_absence_threshold' => 2])
            ->assertFormFieldVisible('status_id')
            ->assertFormFieldVisible('notify_leadership');
    }

    public function test_clearing_the_number_turns_follow_up_off(): void
    {
        $settings = resolve(AbsenceSettings::class);
        $settings->consecutive_absence_threshold = 3;
        $settings->save();
        $this->actingAs($this->administrator());

        Livewire::test(Absences::class)
            ->fillForm(['consecutive_absence_threshold' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings->refresh();

        $this->assertNull($settings->threshold());
    }

    public function test_the_number_must_be_at_least_one(): void
    {
        $this->actingAs($this->administrator());

        Livewire::test(Absences::class)
            ->fillForm(['consecutive_absence_threshold' => 0])
            ->call('save')
            ->assertHasFormErrors(['consecutive_absence_threshold']);
    }

    public function test_a_member_who_is_not_an_administrator_is_refused(): void
    {
        $this->actingAs(User::factory()->createQuietly());

        $this->assertFalse(Absences::canAccess());
        Livewire::test(Absences::class)->assertForbidden();
    }

    private function administrator(): User
    {
        $user = User::factory()->createQuietly();
        $user->assignRole(Utils::getSuperAdminName());

        return $user;
    }
}
