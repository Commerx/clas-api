<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A message from the public contact form on the marketing site.
 *
 * The sender here is a stranger — there is no account behind the address, and
 * nothing has verified that they own it — so the two rules App\Mail\IssueReported
 * arrived at matter more, not less:
 *
 *  - From: is this application's own address, never the sender's. Mail sent
 *    as an address on a domain we do not own fails SPF and DKIM, and for a
 *    form open to the whole internet that address is simply whatever was
 *    typed into it. The sender goes in Reply-To, which is what answering
 *    them actually needs.
 *  - Every field is escaped by Blade. The old web form's template echoed
 *    them raw, so anyone passing by could put markup or a link into the mail
 *    an administrator reads.
 *
 * The subject is fixed rather than taken from the message, so the form cannot
 * choose what lands in the inbox's subject line.
 */
class ContactMessage extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $senderName,
        public string $senderEmail,
        public string $body,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            replyTo: [new Address($this->senderEmail, $this->senderName)],
            subject: 'Canadian Land Access Systems - Website Enquiry',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.contact-message',
            with: ['subject' => 'Canadian Land Access Systems - Website Enquiry'],
        );
    }
}
