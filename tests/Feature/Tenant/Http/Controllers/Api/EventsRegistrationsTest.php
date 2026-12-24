<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Models\Enums\EventRegistrationStatus;
use App\Models\Enums\ScheduleEndType;
use App\Models\Enums\ScheduleFrequency;
use App\Models\Event;
use App\Models\EventOccurrence;
use App\Models\EventRegistration;
use App\Models\Schedule;
use App\Models\User;
use App\Services\EventOccurrenceService;
use App\Services\EventRegistrationService;
use Illuminate\Support\Facades\Date;

use function sprintf;

class EventsRegistrationsTest extends ApiTestCase
{
    public function test_can_list_registrations_for_an_event(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        EventRegistrationService::respond(EventOccurrenceService::nearest($event), $user, EventRegistrationStatus::GOING);

        $this->withToken($this->apiKey(['view:event', 'view:eventregistration']))
            ->getJson(sprintf('/events/%s/registrations', $event->getKey()))
            ->assertSuccessful()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $user->getKey())
            ->assertJsonPath('data.0.status', EventRegistrationStatus::GOING->value)
            ->assertJsonStructure(['data', 'links', 'meta']);
    }

    public function test_can_include_registrations_on_the_event_resource(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        EventRegistrationService::respond(EventOccurrenceService::nearest($event), $user, EventRegistrationStatus::TENTATIVE);

        $this->withToken($this->apiKey(['view:event']))
            ->getJson(sprintf('/events/%s?include=event_registrations.user', $event->getKey()))
            ->assertSuccessful()
            ->assertJsonPath('data.event_registrations.0.user_id', $user->getKey())
            ->assertJsonPath('data.event_registrations.0.status', EventRegistrationStatus::TENTATIVE->value)
            ->assertJsonPath('data.event_registrations.0.user.id', $user->getKey());
    }

    public function test_lists_effective_registrations_for_a_repeating_occurrence(): void
    {
        $this->travelTo(Date::parse('2026-06-01 12:00:00'));
        $event = $this->makeWeeklyEvent(Date::parse('2026-06-04 20:00:00'));
        $seriesUser = User::factory()->createQuietly();
        $overrideUser = User::factory()->createQuietly();
        $first = EventOccurrenceService::find($event, Date::parse('2026-06-04 20:00:00'));
        $second = EventOccurrenceService::find($event, Date::parse('2026-06-11 20:00:00'));

        EventRegistrationService::respond($first, $seriesUser, EventRegistrationStatus::GOING, wholeSeries: true);
        EventRegistrationService::respond($first, $overrideUser, EventRegistrationStatus::GOING, wholeSeries: true);
        EventRegistrationService::respond($second, $overrideUser, EventRegistrationStatus::NOT_GOING);

        $this->withToken($this->apiKey(['view:event', 'view:eventregistration']))
            ->getJson(sprintf('/events/%s/registrations?occurrence=%s', $event->getKey(), $second->starts->getTimestamp()))
            ->assertSuccessful()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['user_id' => $seriesUser->getKey(), 'status' => EventRegistrationStatus::GOING->value, 'event_occurrence_id' => null])
            ->assertJsonFragment(['user_id' => $overrideUser->getKey(), 'status' => EventRegistrationStatus::NOT_GOING->value]);
    }

    public function test_can_create_an_rsvp_for_a_member(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.user_id', $user->getKey())
            ->assertJsonPath('data.status', EventRegistrationStatus::GOING->value)
            ->assertJsonPath('data.event_id', $event->getKey());

        $this->assertDatabaseHas('events_registrations', [
            'event_id' => $event->getKey(),
            'user_id' => $user->getKey(),
            'status' => EventRegistrationStatus::GOING->value,
            'event_occurrence_id' => null,
        ]);
    }

    public function test_can_update_an_rsvp(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        $registration = EventRegistrationService::respond(EventOccurrenceService::nearest($event), $user, EventRegistrationStatus::GOING);

        $this->withToken($this->apiKey(['update:eventregistration']))
            ->patchJson(sprintf('/events/%s/registrations/%s', $event->getKey(), $registration->getKey()), [
                'status' => EventRegistrationStatus::NOT_GOING->value,
            ])
            ->assertSuccessful()
            ->assertJsonPath('data.status', EventRegistrationStatus::NOT_GOING->value);

        $this->assertSame(EventRegistrationStatus::NOT_GOING, $registration->fresh()->status);
    }

    public function test_can_delete_an_rsvp(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        $registration = EventRegistrationService::respond(EventOccurrenceService::nearest($event), $user, EventRegistrationStatus::GOING);

        $this->withToken($this->apiKey(['delete:eventregistration']))
            ->deleteJson(sprintf('/events/%s/registrations/%s', $event->getKey(), $registration->getKey()))
            ->assertSuccessful();

        $this->assertDatabaseMissing('events_registrations', ['id' => $registration->getKey()]);
    }

    public function test_repeating_event_rsvp_can_target_one_occurrence(): void
    {
        $this->travelTo(Date::parse('2026-06-01 12:00:00'));
        $event = $this->makeWeeklyEvent(Date::parse('2026-06-04 20:00:00'));
        $user = User::factory()->createQuietly();
        $occurrence = EventOccurrenceService::find($event, Date::parse('2026-06-11 20:00:00'));

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::TENTATIVE->value,
                'occurrence' => $occurrence->starts->getTimestamp(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', EventRegistrationStatus::TENTATIVE->value);

        $registration = EventRegistration::query()->where('event_id', $event->getKey())->where('user_id', $user->getKey())->sole();
        $this->assertNotNull($registration->event_occurrence_id);
        $this->assertSame(
            EventRegistrationStatus::TENTATIVE,
            EventRegistrationService::responseFor(EventOccurrenceService::find($event->refresh(), $occurrence->starts), $user),
        );
    }

    public function test_store_is_refused_when_registration_is_closed(): void
    {
        $event = $this->makeOneTimeEvent(['registration_enabled' => false]);
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Registration for this event is closed.');

        $this->assertDatabaseMissing('events_registrations', [
            'event_id' => $event->getKey(),
            'user_id' => $user->getKey(),
        ]);
    }

    public function test_store_is_refused_when_the_deadline_has_passed(): void
    {
        $event = $this->makeOneTimeEvent(['registration_deadline' => now()->subHour()]);
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertUnprocessable();
    }

    public function test_store_is_refused_for_a_cancelled_occurrence(): void
    {
        $this->travelTo(Date::parse('2026-06-01 12:00:00'));
        $event = $this->makeWeeklyEvent(Date::parse('2026-06-04 20:00:00'));
        EventOccurrence::factory()->for($event)->cancelled()->createQuietly([
            'starts' => Date::parse('2026-06-04 20:00:00'),
            'ends' => Date::parse('2026-06-04 21:00:00'),
        ]);
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
                'occurrence' => Date::parse('2026-06-04 20:00:00')->getTimestamp(),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'This occurrence of the event has been cancelled.');
    }

    public function test_attendance_status_is_rejected_on_store(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::ATTENDED->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status', 'error.errors');
    }

    public function test_cannot_list_registrations_without_the_registration_scope(): void
    {
        $event = $this->makeOneTimeEvent();

        $this->withToken($this->apiKey(['view:event']))
            ->getJson(sprintf('/events/%s/registrations', $event->getKey()))
            ->assertForbidden();
    }

    public function test_cannot_create_an_rsvp_without_the_create_scope(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['view:event', 'view:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertForbidden();
    }

    public function test_list_includes_attendance_when_it_exists(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        EventRegistration::query()->create([
            'event_id' => $event->getKey(),
            'user_id' => $user->getKey(),
            'status' => EventRegistrationStatus::ATTENDED,
            'checked_in_at' => now(),
        ]);

        $response = $this->withToken($this->apiKey(['view:event', 'view:eventregistration']))
            ->getJson(sprintf('/events/%s/registrations?include=user', $event->getKey()))
            ->assertSuccessful()
            ->assertJsonPath('data.0.status', EventRegistrationStatus::ATTENDED->value)
            ->assertJsonPath('data.0.user.id', $user->getKey());

        $this->assertNotNull($response->json('data.0.checked_in_at'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOneTimeEvent(array $attributes = []): Event
    {
        $starts = now()->addDay();

        return Event::factory()->createQuietly([
            'all_day' => false,
            'starts' => $starts,
            'ends' => $starts->copy()->addHour(),
            'registration_enabled' => true,
            'registration_deadline' => null,
            ...$attributes,
        ]);
    }

    private function makeWeeklyEvent(mixed $start): Event
    {
        $event = Event::factory()->createQuietly([
            'all_day' => false,
            'repeats' => true,
            'starts' => $start,
            'ends' => $start->copy()->addHour(),
            'registration_enabled' => true,
            'registration_deadline' => null,
        ]);
        Schedule::factory()->for($event, 'repeatable')->createQuietly([
            'start' => $start,
            'duration' => 1,
            'frequency' => ScheduleFrequency::WEEKLY,
            'interval' => 1,
            'end_type' => ScheduleEndType::NEVER,
        ]);

        return $event->refresh();
    }
}
