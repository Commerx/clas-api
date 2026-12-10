<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * What is waiting for a land owner today.
 *
 * Ported from views/mail/requests-notification.php. Two changes:
 *
 * The Accept and Deny buttons pointed at a page on the old web application.
 * They are rendered only when `clas.owner_digest.action_url_base` names
 * somewhere that can still serve them; with no base the message points at the
 * app instead, which does not break when the site goes.
 *
 * The blind copy to an individual's personal address is not carried over.
 */
class OwnerDigest extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, object>  $requests
     * @param  array<int, object>  $bookings
     */
    public function __construct(
        public string $ownerName,
        public array $requests,
        public array $bookings,
        public ?string $actionUrlBase = null,
    ) {}

    public function envelope(): Envelope
    {
        // The original picks its subject the same way: pending requests are
        // the thing needing a decision, so they win when both are present.
        $subject = $this->requests !== []
            ? 'Canadian Land Access Systems - You have pending requests'
            : 'Canadian Land Access Systems - You have upcoming bookings';

        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.owner-digest',
            with: [
                'subject' => $this->envelope()->subject,
            ],
        );
    }
}
