<?php

namespace App\Listeners;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * Stops a non-production deployment mailing anybody it should not.
 *
 * The dev host runs against a copy of the production database and runs the
 * same scheduled jobs. The scrub rewrites addresses to `@dev.invalid`, but
 * that is one SQL script standing between a staging cron and the real
 * mailing list — and it only covers rows that existed when it ran. A fresh
 * import, a table the scrub does not know about, a row restored by hand: any
 * of those puts a live address back within reach of something that sends on
 * a schedule.
 *
 * `clas.mail_allowed_domains` is the second lock, checked at the last moment
 * before a message leaves. Empty means no restriction, which is production.
 *
 * **It cancels rather than redirects.** Laravel's `Mail::alwaysTo()` would
 * send everything to one inbox instead, which hides the mistake: the message
 * still went out, and somebody has to read it to notice it was addressed to
 * a customer. A cancelled message leaves a log line and nothing else.
 *
 * All or nothing, deliberately. A message addressed to one colleague and one
 * customer is not half-safe, and quietly dropping the customer from the
 * recipients would send a message that reads as though it reached everybody.
 */
class BlockUnapprovedRecipients
{
    /** @return bool false cancels the send */
    public function handle(MessageSending $event): bool
    {
        $allowed = array_map('strtolower', (array) config('clas.mail_allowed_domains'));

        if ($allowed === []) {
            return true;
        }

        $recipients = $this->recipients($event);

        // No recipients at all is somebody else's problem; this is not the
        // place to decide a message is malformed.
        if ($recipients === []) {
            return true;
        }

        $blocked = array_values(array_filter(
            $recipients,
            static function (string $address) use ($allowed): bool {
                $at = strrpos($address, '@');

                if ($at === false) {
                    return true;
                }

                return ! in_array(strtolower(substr($address, $at + 1)), $allowed, true);
            },
        ));

        if ($blocked === []) {
            return true;
        }

        Log::warning('Mail cancelled: a recipient is outside this deployment\'s allowed domains.', [
            'subject' => $event->message->getSubject(),
            'blocked' => $blocked,
            'allowed_domains' => $allowed,
        ]);

        return false;
    }

    /**
     * Every address the message would reach, headers included.
     *
     * To, cc and bcc all deliver. Checking only `To` would let a blind copy
     * through, which is exactly the header somebody adds for debugging and
     * forgets.
     *
     * @return array<int, string>
     */
    private function recipients(MessageSending $event): array
    {
        $addresses = [];

        foreach (['getTo', 'getCc', 'getBcc'] as $header) {
            foreach ((array) $event->message->{$header}() as $address) {
                $addresses[] = $address->getAddress();
            }
        }

        return array_values(array_unique(array_filter($addresses)));
    }
}
