<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google reCAPTCHA v2 verification, for the website's contact form.
 *
 * Nothing else in this API uses it: the mobile app has no captcha and could
 * not show one, so every other open endpoint is held by its rate limit alone.
 *
 * ## The two failures are not the same failure
 *
 * A verdict of "not a human" is Google answering the question, and this
 * refuses the message. Being unable to reach Google — a timeout, a 5xx, a
 * DNS failure — is not an answer, and treating it as one would mean an
 * outage at Google takes the contact form down with it. So a definite no is
 * honoured and an absent verdict is not: that case is logged and the message
 * goes through on the honeypot and the per-sender rate limit, which is
 * exactly the protection the form had before this existed.
 *
 * This is the opposite of the choice App\Http\Controllers\Api\V1\StripeWebhookController
 * makes, deliberately. There, an unverified payload could revoke a paid
 * subscription, so refusing costs nothing and Stripe retries. Here, refusing
 * costs a landowner their only way of reaching CLAS, and the thing being
 * prevented is unwanted mail in an inbox.
 */
class Recaptcha
{
    private const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    /** Whether a secret is configured at all. */
    public function configured(): bool
    {
        return trim((string) config('clas.recaptcha.secret')) !== '';
    }

    /**
     * Is this token good?
     *
     * Returns true when the check is switched off, so a caller can treat the
     * answer as "may this message proceed" without asking twice.
     *
     * @param  string|null  $remoteIp  The submitter's address, where it is
     *                                 genuinely known. The website posts from
     *                                 its own server, so it usually is not —
     *                                 and a forwarded header would be set by
     *                                 whoever called us. Pass null rather
     *                                 than something unverified; Google
     *                                 treats the field as optional.
     */
    public function verify(?string $token, ?string $remoteIp = null): bool
    {
        if (! $this->configured()) {
            Log::warning(
                'reCAPTCHA is not configured; the contact form is accepting '
                .'messages on its honeypot and rate limit alone. Set '
                .'RECAPTCHA_SECRET to turn the check on.'
            );

            return true;
        }

        $token = trim((string) $token);

        // Configured, and nothing was sent. That is a refusal, not an outage:
        // a browser that rendered the widget always sends the field.
        if ($token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('clas.recaptcha.timeout'))
                ->post(self::VERIFY_URL, array_filter([
                    'secret' => (string) config('clas.recaptcha.secret'),
                    'response' => $token,
                    'remoteip' => $remoteIp,
                ]));
        } catch (\Throwable $e) {
            report($e);
            Log::warning('reCAPTCHA could not be reached; letting the message through.');

            return true;
        }

        if (! $response->successful()) {
            Log::warning('reCAPTCHA answered '.$response->status().'; letting the message through.');

            return true;
        }

        $body = $response->json();

        /*
         * A body that is not the documented shape is also not a verdict.
         * Only an explicit false is treated as one.
         */
        if (! is_array($body) || ! array_key_exists('success', $body)) {
            Log::warning('reCAPTCHA returned an unexpected body; letting the message through.');

            return true;
        }

        if ($body['success'] === true) {
            return true;
        }

        /*
         * These two mean the request was wrong, not that the submitter was a
         * robot — a missing or malformed secret, usually a deployment that
         * has the wrong key. Worth seeing in the log, because otherwise it
         * presents as every visitor failing the captcha.
         */
        $errors = (array) ($body['error-codes'] ?? []);

        if (array_intersect($errors, ['invalid-input-secret', 'missing-input-secret']) !== []) {
            Log::error('reCAPTCHA rejected this servers secret key: '.implode(', ', $errors));
        }

        return false;
    }
}
