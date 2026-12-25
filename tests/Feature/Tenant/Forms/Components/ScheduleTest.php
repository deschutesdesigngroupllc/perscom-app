<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Forms\Components;

use App\Filament\App\Resources\EventResource\Pages\EditEvent;
use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use Generator;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tenant\TenantTestCase;

class ScheduleTest extends TenantTestCase
{
    protected Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsSuperAdmin();
        $this->travelTo('2026-07-01 12:00:00');

        $this->event = Event::factory()->createQuietly([
            'repeats' => false,
            'all_day' => false,
            'notifications_enabled' => false,
            'registration_enabled' => false,
            'starts' => '2026-07-02 19:00:00',
            'ends' => '2026-07-02 21:00:00',
        ]);
    }

    /**
     * @return Generator<string, array{ScheduleFrequency, list<string>, list<string>}>
     */
    public static function frequencies(): Generator
    {
        yield 'daily' => [ScheduleFrequency::DAILY, [], ['schedule.by_day', 'schedule.by_month_day', 'schedule.by_month']];
        yield 'weekly' => [ScheduleFrequency::WEEKLY, ['schedule.by_day'], ['schedule.by_month_day', 'schedule.by_month']];
        yield 'monthly' => [ScheduleFrequency::MONTHLY, ['schedule.by_month_day'], ['schedule.by_day', 'schedule.by_month']];
        yield 'yearly' => [ScheduleFrequency::YEARLY, ['schedule.by_month'], ['schedule.by_day', 'schedule.by_month_day']];
    }

    public function test_a_new_schedule_defaults_to_weekly_on_today_and_never_ends(): void
    {
        $this->form()
            ->assertFormSet([
                'schedule.interval' => 1,
                'schedule.frequency' => ScheduleFrequency::WEEKLY,
                'schedule.by_day' => ['WE'],
                'schedule.end_type' => ScheduleEndType::NEVER,
            ]);
    }

    /**
     * @param  list<string>  $visible
     * @param  list<string>  $hidden
     */
    #[DataProvider('frequencies')]
    public function test_only_the_fields_a_frequency_needs_are_shown(
        ScheduleFrequency $frequency,
        array $visible,
        array $hidden,
    ): void {
        $form = $this->form()->fillForm(['schedule.frequency' => $frequency->value]);

        collect($visible)->each(fn (string $field): Testable => $form->assertFormFieldVisible($field));
        collect($hidden)->each(fn (string $field): Testable => $form->assertFormFieldHidden($field));
    }

    public function test_the_end_value_appears_only_for_the_chosen_way_of_ending(): void
    {
        $this->form()
            ->assertFormFieldHidden('schedule.count')
            ->assertFormFieldHidden('schedule.until')
            ->fillForm(['schedule.end_type' => ScheduleEndType::AFTER->value])
            ->assertFormFieldVisible('schedule.count')
            ->assertFormFieldHidden('schedule.until')
            ->fillForm(['schedule.end_type' => ScheduleEndType::ON->value])
            ->assertFormFieldHidden('schedule.count')
            ->assertFormFieldVisible('schedule.until');
    }

    public function test_the_unit_agrees_with_the_interval(): void
    {
        $this->form()
            ->assertSee('week')
            ->fillForm(['schedule.interval' => 2])
            ->assertSee('weeks');
    }

    public function test_the_preview_lists_the_next_dates(): void
    {
        $this->form()
            ->fillForm(['schedule.frequency' => ScheduleFrequency::WEEKLY->value, 'schedule.by_day' => ['TH']])
            ->assertSee('Next Dates')
            ->assertSee('Thu, Jul 2, 2026')
            ->assertSee('Thu, Jul 9, 2026');
    }

    public function test_a_weekly_schedule_needs_at_least_one_day(): void
    {
        $this->form()
            ->fillForm(['schedule.by_day' => []])
            ->call('save')
            ->assertHasFormErrors(['schedule.by_day' => 'required']);
    }

    public function test_a_monthly_schedule_that_ends_on_a_date_is_saved_and_loads_back(): void
    {
        $this->form()
            ->fillForm([
                'schedule.interval' => 2,
                'schedule.frequency' => ScheduleFrequency::MONTHLY->value,
                'schedule.by_month_day' => [15],
                'schedule.end_type' => ScheduleEndType::ON->value,
                'schedule.until' => '2026-12-31',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $schedule = $this->event->refresh()->schedule;

        $this->assertSame(ScheduleFrequency::MONTHLY, $schedule->frequency);
        $this->assertSame(2, (int) $schedule->interval);
        $this->assertEquals([15], $schedule->by_month_day?->map(fn (mixed $day): int => (int) $day)->all());
        $this->assertSame(ScheduleEndType::ON, $schedule->end_type);
        $this->assertSame('2026-12-31', $schedule->until?->toDateString());

        Livewire::test(EditEvent::class, ['record' => $this->event->getKey()])
            ->assertFormSet([
                'schedule.interval' => 2,
                'schedule.frequency' => ScheduleFrequency::MONTHLY,
                'schedule.end_type' => ScheduleEndType::ON,
            ])
            ->assertFormFieldVisible('schedule.by_month_day')
            ->assertFormFieldVisible('schedule.until');
    }

    protected function form(): Testable
    {
        return Livewire::test(EditEvent::class, ['record' => $this->event->getKey()])
            ->fillForm(['repeats' => true]);
    }
}
