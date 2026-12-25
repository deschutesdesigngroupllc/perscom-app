@component('mail::message')
# Evolution Scheduled

An evolution has been scheduled for your unit.

**Evolution**: {{ $name }}<br>
**Date**: {{ $date }}<br>
@if ($location)
  **Location**: {{ $location }}<br>
@endif
@if ($units)
  **Units**: {{ $units }}<br>
@endif
@if ($objective)
  **Objective**: {{ $objective }}<br>
@endif

@component('mail::button', ['url' => $url])
  View Event
@endcomponent

@include('emails.partials.sign-off')
@endcomponent
