<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Tenancy\DispatchTenantJob;
use App\Jobs\Tenant\GenerateSeriesEvolutions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Description('Makes the evolutions for the upcoming dates of each repeating event that has a series plan.')]
#[Signature('perscom:generate-series-evolutions')]
class GenerateSeriesEvolutionsCommand extends Command
{
    /**
     * @throws Throwable
     */
    public function handle(): int
    {
        DispatchTenantJob::for(GenerateSeriesEvolutions::class, name: 'Generate Series Evolutions');

        $this->components->info('The series evolutions job has been dispatched.');

        return static::SUCCESS;
    }
}
