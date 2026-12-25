<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Filament\App\Resources\Evolutions;

use App\Filament\App\Resources\EventResource\Pages\EditEvent;
use App\Filament\App\Resources\EventResource\Pages\ViewEvent;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Event;
use App\Models\Evolution;
use Generator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class DecoratedEventTest extends TenantTestCase
{
    /**
     * @return Generator<string, array{EvolutionReportMode, bool}>
     */
    public static function reportModes(): Generator
    {
        yield 'one report per unit' => [EvolutionReportMode::PER_UNIT, false];
        yield 'one report for the evolution' => [EvolutionReportMode::WHOLE_EVOLUTION, false];
        yield 'no report' => [EvolutionReportMode::NONE, true];
    }

    #[DataProvider('reportModes')]
    public function test_take_attendance_is_offered_only_when_no_report_takes_the_roll(
        EvolutionReportMode $mode,
        bool $offered,
    ): void {
        $this->actingAsSuperAdmin();
        $evolution = Evolution::factory()->createQuietly(['report_mode' => $mode]);

        $page = Livewire::test(ViewEvent::class, ['record' => $evolution->event_id])
            ->assertActionVisible('checkInLink');

        $offered
            ? $page->assertActionVisible('takeAttendance')
            : $page->assertActionHidden('takeAttendance');
    }

    public function test_take_attendance_stays_on_a_plain_event(): void
    {
        $this->actingAsSuperAdmin();
        $event = Event::factory()->createQuietly();

        Livewire::test(ViewEvent::class, ['record' => $event->getKey()])
            ->assertActionVisible('takeAttendance')
            ->assertActionVisible('checkInLink');
    }

    #[DataProvider('reportModes')]
    public function test_the_training_record_switch_is_hidden_on_a_decorated_event(EvolutionReportMode $mode): void
    {
        $this->actingAsSuperAdmin();
        $evolution = Evolution::factory()->createQuietly(['report_mode' => $mode]);

        Livewire::test(EditEvent::class, ['record' => $evolution->event_id])
            ->assertFormFieldHidden('creates_training_record');
    }

    public function test_the_training_record_switch_stays_on_a_plain_event(): void
    {
        $this->actingAsSuperAdmin();
        $event = Event::factory()->createQuietly(['all_day' => false]);

        Livewire::test(EditEvent::class, ['record' => $event->getKey()])
            ->assertFormFieldVisible('creates_training_record');
    }
}
