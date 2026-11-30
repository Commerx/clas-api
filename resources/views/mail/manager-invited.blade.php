{{--
    An invitation to manage a listing.

    Ported from views/mail/manager-invite.php, which offered Accept and
    Decline buttons linking to the old web application. The invitation is
    answered in the app now, so this message announces it rather than
    carrying the means to act on it.

    Nothing here is a credential, which is why there is no warning about
    keeping it private: the invitation can only be answered by somebody
    signed in as the invited address.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi {{ $managerName }},<br>

    You have received an invitation from {{ $ownerName }} to help manage
    their property, <strong>{{ $listingName }}</strong>.
</p>

<p>
    Open the CLAS app and sign in with this email address to accept or
    decline it. The invitation is waiting on your account.
</p>

<p>
    If you do not have an account yet, create one with this email address and
    the invitation will be there when you sign in.
</p>

</x-mail.layout>
