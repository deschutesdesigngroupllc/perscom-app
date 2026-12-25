<?php

declare(strict_types=1);

namespace App\Jobs\Tenant;

use App\Contracts\RunsPerTenant;
use App\Jobs\Concerns\RunsForTenant;
use App\Models\EvolutionSeries;
use App\Services\EvolutionService;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class GenerateSeriesEvolutions implements RunsPerTenant, ShouldQueue
{
    use Batchable;
    use InteractsWithQueue;
    use Queueable;
    use RunsForTenant;

    public function __construct(public ?int $tenantKey = null)
    {
        $this->configureForTenancy();
    }

    public function work(): void
    {
        EvolutionSeries::query()
            ->with('event.schedule')
            ->chunkById(100, function (iterable $series): void {
                foreach ($series as $plan) {
                    try {
                        EvolutionService::generateForSeries($plan);
                    } catch (Throwable $throwable) {
                        report($throwable);
                    }
                }
            });
    }
}
