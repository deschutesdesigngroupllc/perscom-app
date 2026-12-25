@component('mail::message')
# After-Action Report Submitted

An After-Action Report has been submitted for a unit below you.

**Evolution**: {{ $name }}<br>
**Filed For**: {{ Str::ucfirst($unit) }}<br>
@if ($submittedBy)
  **Submitted By**: {{ $submittedBy }}<br>
@endif
@if ($summary)
  **Summary**: {{ $summary }}<br>
@endif

@component('mail::button', ['url' => $url])
  View Report
@endcomponent

@include('emails.partials.sign-off')
@endcomponent
