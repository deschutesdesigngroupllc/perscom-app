<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources;

use App\Filament\App\Resources\RankRecordResource\Pages\CreateRankRecord;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;

class RankRecordCreateOptionTest extends TenantTestCase
{
    public function test_rank_create_option_modals_open_without_a_position_relationship(): void
    {
        $this->actingAsSuperAdmin();

        $rankModal = Livewire::test(CreateRankRecord::class)
            ->mountFormComponentAction('rank_id', 'createOption')
            ->assertFormComponentActionMounted('rank_id', 'createOption')
            ->assertHasNoErrors();

        $this->assertStringNotContainsString('relationship [position]', $rankModal->html());

        $documentModal = Livewire::test(CreateRankRecord::class)
            ->mountFormComponentAction('document_id', 'createOption')
            ->assertFormComponentActionMounted('document_id', 'createOption')
            ->assertHasNoErrors();

        $this->assertStringNotContainsString('relationship [position]', $documentModal->html());
    }
}
