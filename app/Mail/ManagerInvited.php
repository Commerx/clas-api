<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * An invitation to manage somebody's listing.
 *
 * The old mail carried accept and decline links to a page on the Yii
 * application. The invitation is answered in the app now, through
 * GET /v1/user/invitations and POST /v1/user/invitations/respond, because
 * that application is being retired.
 *
 * No code in this one, unlike the reset and confirmation mails. The old page
 * required the invited person to be signed in as the account the invitation
 * named, and being that person is the entire authorisation — an emailed
 * secret would add a second, weaker way to prove the same thing.
 *
 * Moving it also closes a gap rather than relocating one. The invitation
 * stored a user_id looked up when it was sent, so an invitation to an address
 * with no account was unanswerable even after that person signed up. The
 * endpoints match on the address too, so the invitation is simply waiting.
 *
 * Two smaller corrections from the old mail: the subject said "his property"
 * regardless of who the owner was, and the owner and listing names were
 * interpolated into HTML unescaped.
 */
class ManagerInvited extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $managerName,
        public string $ownerName,
        public string $listingName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: 'Canadian Land Access Systems - '.$this->ownerName
                .' invites you to manage a property',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.manager-invited',
            with: [
                'subject' => 'Canadian Land Access Systems - invitation to manage a property',
            ],
        );
    }
}
