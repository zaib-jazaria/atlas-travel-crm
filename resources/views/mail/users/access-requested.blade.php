<x-mail::message>
# Welcome, {{ $recipientName }}!

{{ $inviterName }} has invited you to join **{{ $companyName }}** on {{ config('app.name') }}.

<x-mail::panel>
**Your access request**

Company: {{ $companyName }}<br>
@if($agencyCode)
Agency code: {{ $agencyCode }}<br>
@endif
Assigned role: {{ $roleName }}
</x-mail::panel>

Your workspace is ready. Create your password to activate your account.

<x-mail::button :url="$setupUrl">
Create my password
</x-mail::button>

This invitation expires in 48 hours and can only be used once. Your account remains inactive until you complete this step.

If you were not expecting this invitation, please contact the person who invited you.

We look forward to welcoming you,<br>
**{{ $companyName }}**
</x-mail::message>
