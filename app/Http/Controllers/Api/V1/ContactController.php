<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Mail\ContactMessage;
use App\Services\Recaptcha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * The marketing site's contact form.
 *
 * New in this API: the old web application handled its own contact page
 * in-process, and the app never had one. Nothing here touches the database —
 * it validates a stranger's message and mails it to the admin address.
 *
 * It is open, because the people using it have no account; that exemption is
 * recorded in ResponseHygieneTest::PUBLIC_ROUTES.
 *
 * ## Why the per-IP throttle is not the real limit
 *
 * The website submits this from its own server — the form posts to a Next.js
 * server action, which calls us — so every genuine submission arrives from
 * one address, the website's. A per-IP limit tight enough to matter would
 * therefore be a limit on the entire public, and a limit loose enough for the
 * public does nothing against a single abuser arriving by that same route.
 *
 * So the route's `throttle` bounds direct callers (it has to: the rule in
 * ResponseHygieneTest requires one on any open endpoint that sends mail), and
 * the limit that actually protects the inbox is the one below, keyed on the
 * address in the form. That one holds however the request reached us.
 *
 * Should the website ever forward the visitor's own IP, do not trust it for
 * this: a header is set by whoever calls the API, and this endpoint accepts
 * calls from anywhere.
 *
 * ## What actually guards this endpoint
 *
 * Three things, none of which is load-bearing alone:
 *
 *  - the honeypot, which costs a bot nothing to defeat once it knows
 *  - reCAPTCHA, when a secret is configured — see App\Services\Recaptcha,
 *    including why an unreachable Google is not a refusal
 *  - the per-sender rate limit, which holds whatever the other two do
 *
 * The captcha is the only one that needs the website to cooperate, so the
 * endpoint does not assume it: with no secret configured it is off, and the
 * other two still apply. That is a deliberate default. Refusing every message
 * until keys are installed would mean a deployment without them silently
 * removes the only way anyone can reach CLAS from the website, and the thing
 * being prevented here is unwanted mail, not a write to anybody's account.
 */
class ContactController extends Controller
{
    /** Messages one address may send per hour, and the window in seconds. */
    private const PER_SENDER_LIMIT = 5;

    private const PER_SENDER_WINDOW = 3600;

    /**
     * The same answer whether the message was sent, dropped as spam or
     * refused for coming too fast.
     *
     * A sender who fills the form in good faith cannot tell the difference
     * and has nothing to do about it either way, and a sender who is probing
     * learns nothing about what got through.
     */
    private const SENT = 'Thanks — your message is on its way.';

    public function __invoke(Request $request, Recaptcha $recaptcha): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            // The honeypot, if the client sends one. See below.
            'company' => ['nullable', 'string', 'max:255'],
            /*
             * The reCAPTCHA token. Not `required`, because whether one is
             * needed depends on this server's configuration rather than on
             * the request — App\Services\Recaptcha decides, and answers
             * "fine" when the check is off.
             */
            'recaptcha_token' => ['nullable', 'string', 'max:4000'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        /*
         * A field no person sees and no real submission fills in. The website
         * drops these before they reach us, but this endpoint is open to any
         * client, so the check belongs here too — and it answers success, so
         * a bot has no signal to tune against.
         */
        if (trim((string) $request->input('company')) !== '') {
            return ApiResponse::data(['sent' => true, 'message' => self::SENT]);
        }

        /*
         * The captcha, checked before the rate limiter is touched: a message
         * that never had a chance of being sent should not spend one of the
         * sender's five, or a robot could lock a real person out by failing
         * the captcha five times with their address.
         *
         * This is a plain 422 against the field, so the website can mark the
         * widget rather than show a bare error — the person usually just has
         * to tick it again. The service decides what counts as a failure;
         * notably, not being able to reach Google does not.
         */
        if (! $recaptcha->verify($request->input('recaptcha_token'))) {
            return ApiResponse::invalid([
                'recaptcha_token' => ['Please confirm you are not a robot and try again.'],
            ]);
        }

        $email = strtolower(trim((string) $request->input('email')));

        if (RateLimiter::tooManyAttempts($key = 'contact:'.sha1($email), self::PER_SENDER_LIMIT)) {
            return ApiResponse::error(
                'That is a few messages in a row. Please try again later.',
                429,
            );
        }

        RateLimiter::hit($key, self::PER_SENDER_WINDOW);

        $mail = Mail::to(config('clas.admin_email'));

        /*
         * The same copy list a reported issue goes to — the people who answer
         * one are the people who answer the other.
         */
        if ($copies = config('clas.issue_notify_emails')) {
            $mail->bcc($copies);
        }

        $mail->send(new ContactMessage(
            senderName: trim((string) $request->input('name')),
            senderEmail: $email,
            body: trim((string) $request->input('message')),
        ));

        return ApiResponse::data(['sent' => true, 'message' => self::SENT]);
    }
}
