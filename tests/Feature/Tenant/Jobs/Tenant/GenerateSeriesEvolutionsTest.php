<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Jobs\Tenant;

use App\Jobs\Tenant\GenerateSeriesEvolutions;
use App\Models\Evolution;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\BuildsEvolutionSeries;

class GenerateSeriesEvolutionsTest extends TenantTestCase
{
    use BuildsEvolutionSeries;

    public function test_work_makes_the_evolutions_for_the_upcoming_dates_of_each_series(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries();

        new GenerateSeriesEvolutions($this->tenant->getKey())->work();

        $this->assertSame(4, Evolution::query()->where('event_id', $series->event_id)->count());
    }

    public function test_work_makes_nothing_new_on_a_second_run(): void
    {
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $series = $this->makeSeries();
        new GenerateSeriesEvolutions($this->tenant->getKey())->work();

        new GenerateSeriesEvolutions($this->tenant->getKey())->work();

        $this->assertSame(4, Evolution::query()->where('event_id', $series->event_id)->count());
    }

    public function test_work_tells_nobody_about_the_evolutions_it_makes(): void
    {
        Notification::fake();
        $this->travelTo(Date::parse('2027-01-01 12:00:00'));
        $this->makeSeries();

        new GenerateSeriesEvolutions($this->tenant->getKey())->work();

        Notification::assertNothingSent();
    }

    public function test_it_is_routed_to_the_central_connection_when_tenancy_is_enabled(): void
    {
        Queue::fake();
        config(['tenancy.enabled' => true]);

        dispatch(new GenerateSeriesEvolutions($this->tenant->getKey()));

        Queue::assertPushed(
            GenerateSeriesEvolutions::class,
            fn (GenerateSeriesEvolutions $job): bool => $job->connection === 'central'
                && $job->tenantKey === $this->tenant->getKey()
        );
    }
}
