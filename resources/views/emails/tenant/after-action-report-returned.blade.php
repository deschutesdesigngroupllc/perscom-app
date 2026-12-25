@component('mail::message')
# After-Action Report Returned

An After-Action Report you wrote or submitted has been returned for correction. Amend the report to submit it again.

**Evolution**: {{ $name }}<br>
**Filed For**: {{ Str::ucfirst($unit) }}<br>
@if ($returnedBy)
  **Returned By**: {{ $returnedBy }}<br>
@endif
@if ($reason)
  **Reason**: {{ $reason }}<br>
@endif

@component('mail::button', ['url' => $url])
  View Report
@endcomponent

@include('emails.partials.sign-off')
@endcomponent
