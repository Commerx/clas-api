<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * What the overnight jobs did, for the people who watch them.
 *
 * Replaces the mail at the end of the Yii payments cron. That one reported
 * only the renewals, because it was built from what that action had just
 * done; this reports what every recorded job left behind, and says plainly
 * which ones leave no record to report.
 */
class DailyOperationsReport extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string, mixed> $report */
    public function __construct(public array $report) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('notifications.from.address'),
                config('notifications.from.name'),
            ),
            subject: sprintf(
                'CLAS overnight jobs — %s — %d renewals, %s taken',
                $this->report['date'],
                $this->report['renewals']['approved'],
                '$'.$this->report['renewals']['taken'],
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.daily-operations-report',
            with: ['subject' => $this->envelope()->subject],
        );
    }
}
