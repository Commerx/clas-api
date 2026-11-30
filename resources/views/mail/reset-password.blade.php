{{--
    The password reset code.

    Ported from views/mail/recovery.php, which carried a link to the Yii
    application. It carries a code now, because that application is going and
    the app is what finishes the reset.

    The code is shown large and spaced rather than wrapped in a sentence:
    somebody is reading this on a phone and copying it into another screen,
    and a number buried in prose is a number that gets mistyped.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi {{ $name }},
</p>

<p>
    We have received a request to reset the password for your Canadian Land
    Access Systems account. Enter this code in the app to choose a new one.
</p>

<p style="font-family: 'Lucida Console', Monaco, monospace; font-size: 32px;
          letter-spacing: 6px; font-weight: bold; color: #000000;
          padding: 16px 0;">
    {{ $code }}
</p>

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
