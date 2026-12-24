<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Http\Controllers\Api;

use App\Models\Enums\EventRegistrationStatus;
use App\Models\EventOccurrence;
use App\Models\EventRegistration;
use App\Models\User;
use App\Services\EventOccurrenceService;
use App\Services\EventRegistrationService;
use Illuminate\Support\Facades\Date;
use Tests\Traits\MakesRegistrationEvents;

use function sprintf;

class EventsRegistrationsTest extends ApiTestCase
{
    use MakesRegistrationEvents;

    public function test_can_list_registrations_for_an_event(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        EventRegistrationService::respond(
            EventOccurrenceService::nearest($event),
            $user,
            EventRegistrationStatus::GOING,
        );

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
        EventRegistrationService::respond(
            EventOccurrenceService::nearest($event),
            $user,
            EventRegistrationStatus::TENTATIVE,
        );

        $this->withToken($this->apiKey(['view:event']))
            ->getJson(sprintf('/events/%s?include=event_registrations.user', $event->getKey()))
            ->assertSuccessful()
            ->assertJsonPath('data.event_registrations.0.user_id', $user->getKey())
            ->assertJsonPath('data.event_registrations.0.status', EventRegistrationStatus::TENTATIVE->value)
            ->assertJsonPath('data.event_registrations.0.user.id', $user->getKey());
    }

    public function test_lists_every_registration_row_when_occurrence_is_omitted(): void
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
            ->getJson(sprintf('/events/%s/registrations', $event->getKey()))
            ->assertSuccessful()
            ->assertJsonCount(3, 'data');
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

        $response = $this->withToken($this->apiKey(['view:event', 'view:eventregistration']))
            ->getJson(sprintf(
                '/events/%s/registrations?occurrence=%s',
                $event->getKey(),
                $second->starts->getTimestamp(),
            ))
            ->assertSuccessful()
            ->assertJsonCount(2, 'data');

        $rows = collect($response->json('data'))->keyBy('user_id');

        $this->assertSame(EventRegistrationStatus::GOING->value, $rows[$seriesUser->getKey()]['status']);
        $this->assertNull($rows[$seriesUser->getKey()]['event_occurrence_id']);
        $this->assertSame(EventRegistrationStatus::NOT_GOING->value, $rows[$overrideUser->getKey()]['status']);
        $this->assertNotNull($rows[$overrideUser->getKey()]['event_occurrence_id']);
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
        $registration = EventRegistrationService::respond(
            EventOccurrenceService::nearest($event),
            $user,
            EventRegistrationStatus::GOING,
        );

        $this->withToken($this->apiKey(['update:eventregistration']))
            ->patchJson(sprintf('/events/%s/registrations/%s', $event->getKey(), $registration->getKey()), [
                'status' => EventRegistrationStatus::NOT_GOING->value,
            ])
            ->assertSuccessful()
            ->assertJsonPath('data.status', EventRegistrationStatus::NOT_GOING->value);

        $this->assertSame(EventRegistrationStatus::NOT_GOING, $registration->fresh()->status);
    }

    public function test_updating_a_series_rsvp_keeps_the_series_row(): void
    {
        $this->travelTo(Date::parse('2026-06-01 12:00:00'));
        $event = $this->makeWeeklyEvent(Date::parse('2026-06-04 20:00:00'));
        $user = User::factory()->createQuietly();
        $first = EventOccurrenceService::find($event, Date::parse('2026-06-04 20:00:00'));
        $registration = EventRegistrationService::respond(
            $first,
            $user,
            EventRegistrationStatus::GOING,
            wholeSeries: true,
        );

        $this->withToken($this->apiKey(['update:eventregistration']))
            ->patchJson(sprintf('/events/%s/registrations/%s', $event->getKey(), $registration->getKey()), [
                'status' => EventRegistrationStatus::NOT_GOING->value,
            ])
            ->assertSuccessful()
            ->assertJsonPath('data.id', $registration->getKey())
            ->assertJsonPath('data.status', EventRegistrationStatus::NOT_GOING->value)
            ->assertJsonPath('data.event_occurrence_id', null);

        $this->assertSame(1, EventRegistration::query()->where('event_id', $event->getKey())->count());
        $this->assertSame(EventRegistrationStatus::NOT_GOING, $registration->fresh()->status);
        $this->assertNull($registration->fresh()->event_occurrence_id);
    }

    public function test_can_delete_an_rsvp(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        $registration = EventRegistrationService::respond(
            EventOccurrenceService::nearest($event),
            $user,
            EventRegistrationStatus::GOING,
        );

        $this->withToken($this->apiKey(['delete:eventregistration']))
            ->deleteJson(sprintf('/events/%s/registrations/%s', $event->getKey(), $registration->getKey()))
            ->assertSuccessful();

        $this->assertDatabaseMissing('events_registrations', ['id' => $registration->getKey()]);
    }

    public function test_omitted_occurrence_uses_the_current_or_next_unfinished_date(): void
    {
        $this->travelTo(Date::parse('2026-06-05 09:00:00'));
        $event = $this->makeWeeklyEvent(Date::parse('2026-06-04 20:00:00'));
        $user = User::factory()->createQuietly();
        $next = EventOccurrenceService::find($event, Date::parse('2026-06-11 20:00:00'));

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', EventRegistrationStatus::GOING->value);

        $registration = EventRegistration::query()
            ->where('event_id', $event->getKey())
            ->where('user_id', $user->getKey())
            ->sole();

        $this->assertSame(
            EventOccurrenceService::registrationOccurrenceId($next),
            $registration->event_occurrence_id,
        );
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

        $registration = EventRegistration::query()
            ->where('event_id', $event->getKey())
            ->where('user_id', $user->getKey())
            ->sole();
        $this->assertNotNull($registration->event_occurrence_id);
        $this->assertSame(
            EventRegistrationStatus::TENTATIVE,
            EventRegistrationService::responseFor(
                EventOccurrenceService::find($event->refresh(), $occurrence->starts),
                $user,
            ),
        );
    }

    public function test_store_is_refused_when_registration_is_closed(): void
    {
        $event = $this->makeOneTimeEvent(attributes: ['registration_enabled' => false]);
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
        $event = $this->makeOneTimeEvent(attributes: ['registration_deadline' => now()->subHour()]);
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

    public function test_store_and_update_are_refused_after_attendance_is_recorded(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();
        $registration = EventRegistration::factory()->createQuietly([
            'event_id' => $event->getKey(),
            'user_id' => $user->getKey(),
            'status' => EventRegistrationStatus::ATTENDED,
            'checked_in_at' => now(),
        ]);

        $this->withToken($this->apiKey(['create:eventregistration', 'update:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Attendance has already been recorded for this registration.');

        $this->withToken($this->apiKey(['update:eventregistration']))
            ->patchJson(sprintf('/events/%s/registrations/%s', $event->getKey(), $registration->getKey()), [
                'status' => EventRegistrationStatus::GOING->value,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Attendance has already been recorded for this registration.');

        $this->assertSame(EventRegistrationStatus::ATTENDED, $registration->fresh()->status);
    }

    public function test_invalid_occurrence_is_rejected(): void
    {
        $event = $this->makeOneTimeEvent();
        $user = User::factory()->createQuietly();

        $this->withToken($this->apiKey(['view:event', 'view:eventregistration']))
            ->getJson(sprintf('/events/%s/registrations?occurrence=not-a-date', $event->getKey()))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('occurrence', 'error.errors');

        $this->withToken($this->apiKey(['create:eventregistration']))
            ->postJson(sprintf('/events/%s/registrations', $event->getKey()), [
                'user_id' => $user->getKey(),
                'status' => EventRegistrationStatus::GOING->value,
                'occurrence' => ['not-a-date'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('occurrence', 'error.errors');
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
        EventRegistration::factory()->createQuietly([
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
}
