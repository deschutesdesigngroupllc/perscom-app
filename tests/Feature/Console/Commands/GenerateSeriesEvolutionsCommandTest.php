<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Jobs\Tenant\GenerateSeriesEvolutions;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class GenerateSeriesEvolutionsCommandTest extends TestCase
{
    public function test_command_dispatches_a_tenant_batch(): void
    {
        Bus::fake();

        $this->artisan('perscom:generate-series-evolutions')->assertSuccessful();

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->name === 'Generate Series Evolutions');
    }

    public function test_command_dispatches_the_job_when_self_hosted(): void
    {
        config(['tenancy.enabled' => false]);

        Bus::fake();

        $this->artisan('perscom:generate-series-evolutions')->assertSuccessful();

        Bus::assertDispatched(GenerateSeriesEvolutions::class);
    }
}
