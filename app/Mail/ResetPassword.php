<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The password reset code, typed into the app.
 *
 * Ported from views/mail/recovery.php, which carried a link to a page on the
 * Yii application. That application is being retired, so the mail carries a
 * code and the app finishes the reset against
 * POST /v1/security/reset-password.
 *
 * A code rather than a link to a page on this API deliberately: a reset form
 * on the web would need a host that outlives the old site, and the only
 * candidate is a brochure site built outside this codebase. Making the only
 * route to recovering an account depend on that is worse than asking someone
 * to type six digits.
 *
 * The code expires after config('clas.recover_within') seconds, which the
 * message states — the old one did not, so a user coming back to an old mail
 * got an error page with no explanation.
 */
class ResetPassword extends Mailable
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
            subject: 'Reset your Canadian Land Access Systems password',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.reset-password',
            with: ['subject' => 'Reset your Canadian Land Access Systems password'],
        );
    }
}
