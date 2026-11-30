{{--
    The registration confirmation code.

    Ported from views/mail/confirmation.php, which linked to the Yii
    application's confirmation page. A code now, for the same reason as the
    password reset, and more pressingly: an unconfirmed account cannot log in,
    so this message is the only way into a new account.
--}}
<x-mail.layout :subject="$subject">

<p>
    Welcome {{ $name }},
</p>

<p>
    Thank you for becoming a valued user at Canadian Land Access Systems.
    Enter this code in the app to confirm your email address and finish
    setting up your account.
</p>

<p style="font-family: 'Lucida Console', Monaco, monospace; font-size: 32px;
          letter-spacing: 6px; font-weight: bold; color: #000000;
          padding: 16px 0;">
    {{ $code }}
</p>

<p>
    This code stops working in {{ $hours }} hours. If it expires, the app can
    send you another one.
</p>

<p>
    If you did not create an account, you can ignore this email.
</p>

<p>
    Again, welcome to the gateway of adventures!
</p>

</x-mail.layout>
