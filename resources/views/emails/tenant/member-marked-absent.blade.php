@component('mail::message')
# Marked Absent

You were marked Absent from an evolution. If this is a mistake or you had leave, contact your leadership.

**Evolution**: {{ $name }}<br>
**Date**: {{ $date }}<br>
@if ($unit)
  **Unit**: {{ $unit }}<br>
@endif

@component('mail::button', ['url' => $url])
  View Report
@endcomponent

@include('emails.partials.sign-off')
@endcomponent
