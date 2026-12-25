@component('mail::message')
# After-Action Report Reviewed

An After-Action Report you wrote or submitted has been reviewed.

**Evolution**: {{ $name }}<br>
**Filed For**: {{ Str::ucfirst($unit) }}<br>
@if ($reviewedBy)
  **Reviewed By**: {{ $reviewedBy }}<br>
@endif
@if ($comment)
  **Comment**: {{ $comment }}<br>
@endif

@component('mail::button', ['url' => $url])
  View Report
@endcomponent

@include('emails.partials.sign-off')
@endcomponent
