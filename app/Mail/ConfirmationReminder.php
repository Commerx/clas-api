<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A nudge to somebody who signed up and never confirmed their address.
 *
 * Ported from views/mail/email-verification-notification.php, which carried a
 * link to the Yii application's confirm page. It carries a code now, like
 * ConfirmEmail, because that page is going.
 *
 * The code is freshly issued and **replaces whatever was in the welcome
 * mail** — one live code per purpose, by the unique key on `auth_codes`. The
 * message says so, because somebody who still has the original open would
 * otherwise type a code that has just stopped working.
 *
 * `accessEndsOn` is the date the grace period closes, which is the thing that
 * makes this urgent rather than decorative.
 */
class ConfirmationReminder extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $code,
        public string $accessEndsOn,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: 'Please confirm your Canadian Land Access Systems email',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.confirmation-reminder',
            with: ['subject' => 'Please confirm your Canadian Land Access Systems email'],
        );
    }
}
