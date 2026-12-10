<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells a requester that an imported listing's owner never answered.
 *
 * Only for listings CLAS imported from a provincial dataset — `source` set,
 * and a contact address or phone on the record. Those owners have no CLAS
 * account, so nobody was ever going to press accept: the request was always
 * going to run out, and saying "declined by the land owner" would be untrue.
 *
 * Ported from views/mail/request-access-timedout.php, with one correction.
 * That version told the requester the window was 48 hours, which matched
 * neither of the two jobs that expire these — one at 24 hours, the other at
 * 36. The window is passed in from `clas.request_expiry_hours` now, so the
 * number in the message is the number the code uses.
 *
 * The old version also blind-copied an individual's personal address on every
 * send. That is not carried over.
 */
class RequestTimedOut extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $requesterName,
        public string $propertyName,
        public string $requestedOn,
        public int $windowHours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: 'Your Access Request has timed out',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.request-timed-out',
            with: ['subject' => 'Your Access Request has timed out'],
        );
    }
}
