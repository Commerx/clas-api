{{--
    A nudge to confirm, with the date access ends.

    Ported from views/mail/email-verification-notification.php. A code rather
    than a link, as in confirm-email.blade.php, and the chip is built the same
    way: nested tables, because a table cell is the one container Outlook
    renders padding on reliably.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi {{ $name }},
</p>

<p>
    Thank you for becoming a valued user at Canadian Land Access Systems. We
    noticed you have not confirmed your email address yet. Enter this code in
    the app to confirm it and keep your account active.
</p>

<table border="0" cellspacing="0" cellpadding="0" width="100%">
<tbody>
<tr>
<td align="center" style="padding: 10px 0 24px;">

    <table border="0" cellspacing="0" cellpadding="0">
    <tbody>
    <tr>
    <td align="center" bgcolor="#F6F6F6"
        style="padding: 18px 32px; border: 1px solid #DDDDDD;
               font-family: 'Lucida Console', Monaco, monospace; font-size: 34px;
               line-height: 1; font-weight: bold; color: #000000;
               letter-spacing: 8px; text-indent: 8px;">
        {{ $code }}
    </td>
    </tr>
    </tbody>
    </table>

</td>
</tr>
</tbody>
</table>

<p>
    This is a new code, and it replaces any we sent you earlier &mdash; if you
    still have the welcome email open, use the code above instead.
</p>

<p>
    Please confirm before <strong>{{ $accessEndsOn }}</strong>. After that date
    your account stops working until the address is confirmed.
</p>

<p>
    Welcome to the gateway of adventures!
</p>

</x-mail.layout>
