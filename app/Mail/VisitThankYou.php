<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Thanks somebody for a visit and asks for a review.
 *
 * Ported from views/mail/app-review-email.php. The old version blind-copied
 * an individual's personal address on every send; that is not carried over.
 */
class VisitThankYou extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $requesterName,
        public string $propertyName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: 'Thank you for visiting '.$this->propertyName.'!',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.visit-thank-you',
            with: ['subject' => 'Thank you for visiting '.$this->propertyName.'!'],
        );
    }
}
