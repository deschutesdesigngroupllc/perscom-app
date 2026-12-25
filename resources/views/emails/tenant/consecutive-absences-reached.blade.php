@component('mail::message')
# Consecutive Absences Reached

A member you lead has reached the limit of consecutive unexcused absences.

**Member**: {{ $member }}<br>
@if ($unit)
  **Unit**: {{ $unit }}<br>
@endif
**Consecutive Absences**: {{ $count }}<br>
@if ($status)
  **Status Applied**: {{ $status }}<br>
@endif

@if (filled($missed))
**Missed Evolutions**

@foreach ($missed as $evolution)
- {{ $evolution }}
@endforeach
@endif

@component('mail::button', ['url' => $url])
  View Profile
@endcomponent

@include('emails.partials.sign-off')
@endcomponent
