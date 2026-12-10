{{--
    An access request against an imported listing that nobody answered.

    Ported from views/mail/request-access-timedout.php. Two changes: the
    window is stated from configuration rather than hardcoded as 48 hours,
    which was true of neither job that expires these; and the blind copy to
    an individual's personal address is gone.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi {{ $requesterName }},
</p>

<p>
    Thank you for your interest in <strong>{{ $propertyName }}</strong>, submitted
    on {{ $requestedOn }}. Unfortunately your booking request has timed out,
    because the landowner did not respond within the
    {{ $windowHours }}-hour window.
</p>

<p>
    We will continue to reach out to the landowner on your behalf, and will let
    you know if they decide to join CLAS. In the meantime you are welcome to
    submit a booking request for another property.
</p>

<p>
    If you have any questions or need a hand, contact us at
    <a href="mailto:support@canadianlandaccess.com">support@canadianlandaccess.com</a>
    or 1-844-857-2527 (CLAS).
</p>

<p>
    Thank you for your understanding.<br>
    Customer Support Team, CLAS
</p>

</x-mail.layout>
