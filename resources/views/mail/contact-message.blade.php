{{--
    An enquiry from the marketing site's contact form.

    Nothing here is trusted: the name, address and body are whatever a
    stranger typed. Blade escapes each of them, and the body is escaped
    before nl2br so the line breaks are ours and the content is not.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi CLAS Admin,<br>

    {{ $senderName }} ({{ $senderEmail }}) sent the message below through the
    website contact form today ({{ now()->format('M d, Y') }}).
</p>

<p>
    {!! nl2br(e($body)) !!}
</p>

<p>
    Replying to this mail goes to {{ $senderEmail }}. That address has not
    been verified — it is only what was typed into the form.
</p>

</x-mail.layout>
