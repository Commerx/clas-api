{{--
    The password reset code.

    Ported from views/mail/recovery.php, which carried a link to the Yii
    application. It carries a code now, because that application is going and
    the app is what finishes the reset.

    The code sits in a centred box of its own rather than in a sentence:
    somebody is reading this on a phone and copying it into another screen,
    and a number buried in prose is a number that gets mistyped. Nested
    tables and inline styles because mail clients discard <style> blocks, and
    a table cell is the one container Outlook renders padding on reliably.

    `text-indent` matches `letter-spacing` on purpose — letter-spacing adds
    its gap after the last character too, which pushes the digits off-centre
    inside the box without it.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi {{ $name }},
</p>

<p>
    We have received a request to reset the password for your Canadian Land
    Access Systems account. Enter this code in the app to choose a new one.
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
    This code stops working in {{ $hours }} hours, and it can only be used
    once. If you enter it wrongly a few times it stops working too — just ask
    for another.
</p>

<p>
    If you did not ask to reset your password, you can ignore this email and
    your password will stay as it is. Nobody can use this code without it.
</p>

</x-mail.layout>
