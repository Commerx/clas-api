<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The code that completes a registration.
 *
 * Ported from views/mail/confirmation.php, which linked to a page on the Yii
 * application. The app takes the code instead, against
 * POST /v1/user/confirm-email.
 *
 * This is the more urgent half of moving off that application. An unconfirmed
 * account is refused at login — see SecurityController::login — so a signup
 * whose confirmation link had died would leave someone with an account they
 * could never enter and no way to say so.
 *
 * The code expires after config('clas.confirm_within') seconds, and
 * user/send-confirmation-code issues a fresh one.
 */
class ConfirmEmail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $code,
        public int $hours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: 'Confirm your Canadian Land Access Systems account',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.confirm-email',
            with: ['subject' => 'Confirm your Canadian Land Access Systems account'],
        );
    }
}
