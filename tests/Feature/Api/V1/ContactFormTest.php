<?php

namespace Tests\Feature\Api\V1;

use App\Mail\ContactMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The public contact form.
 *
 * Nothing here needs the database or the fixture account — the endpoint reads
 * no table and writes none — so unlike the rest of the V1 suite these tests
 * never skip.
 *
 * What is worth holding: that the form cannot be used to send mail *as*
 * somebody, that it cannot be used to send a lot of it, and that it does not
 * report back which of those happened.
 */
class ContactFormTest extends TestCase
{
    private const VALID = [
        'name' => 'Dana Whitfield',
        'email' => 'dana@example.com',
        'message' => 'I have 200 acres near Thunder Bay and would like to know how listing works.',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        RateLimiter::clear('contact:'.sha1(self::VALID['email']));

        /*
         * The captcha is off by default here, which is also the default a
         * fresh deployment has. The tests that care about it turn it on
         * themselves, so the rest read as the form without one.
         */
        config(['clas.recaptcha.secret' => '']);

        // Nothing in this suite may reach Google.
        Http::preventStrayRequests();
    }

    /** A server with a secret configured, and Google's answer to go with it. */
    private function captchaConfigured(bool $humanVerdict): void
    {
        config(['clas.recaptcha.secret' => 'test-secret']);

        Http::fake([
            'www.google.com/recaptcha/*' => Http::response(
                $humanVerdict
                    ? ['success' => true, 'challenge_ts' => '2026-01-01T00:00:00Z']
                    : ['success' => false, 'error-codes' => ['invalid-input-response']],
            ),
        ]);
    }

    public function test_a_valid_message_is_mailed_to_the_admin_address(): void
    {
        $this->postJson('/v1/contact', self::VALID)
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', true);

        Mail::assertSent(ContactMessage::class, function (ContactMessage $mail) {
            return $mail->hasTo(config('clas.admin_email'))
                && $mail->senderEmail === 'dana@example.com'
                && str_contains($mail->body, 'Thunder Bay');
        });
    }

    /**
     * From: is ours and Reply-To is theirs.
     *
     * The old web form sent as the visitor's own address, which fails SPF and
     * DKIM for every domain we do not own — and on a form open to the public
     * that address is simply whatever was typed in.
     */
    public function test_the_message_is_sent_from_this_application_not_the_sender(): void
    {
        $this->postJson('/v1/contact', self::VALID)->assertStatus(200);

        Mail::assertSent(ContactMessage::class, function (ContactMessage $mail) {
            $envelope = $mail->envelope();

            return $envelope->from->address === config('notifications.from.address')
                && $envelope->replyTo[0]->address === 'dana@example.com';
        });
    }

    /** The sender does not get to choose the subject line of our inbox. */
    public function test_the_subject_is_fixed_and_not_taken_from_the_message(): void
    {
        $this->postJson('/v1/contact', [
            'name' => 'Dana Whitfield',
            'email' => 'dana@example.com',
            'message' => "Subject: URGENT ACCOUNT NOTICE\nPlease read this immediately.",
        ])->assertStatus(200);

        Mail::assertSent(ContactMessage::class, function (ContactMessage $mail) {
            return $mail->envelope()->subject === 'Canadian Land Access Systems - Website Enquiry';
        });
    }

    public function test_it_needs_a_name_an_address_and_a_message(): void
    {
        $response = $this->postJson('/v1/contact', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        foreach (['name', 'email', 'message'] as $field) {
            $this->assertArrayHasKey($field, $response->json('errors'));
        }

        Mail::assertNothingSent();
    }

    public function test_it_refuses_an_address_that_is_not_one(): void
    {
        $this->postJson('/v1/contact', [...self::VALID, 'email' => 'dana@@example'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['email']]);

        Mail::assertNothingSent();
    }

    public function test_it_refuses_a_message_too_short_to_act_on(): void
    {
        $this->postJson('/v1/contact', [...self::VALID, 'message' => 'hi'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['message']]);

        Mail::assertNothingSent();
    }

    /**
     * The honeypot answers success and sends nothing.
     *
     * Answering 422 would tell a bot which field gave it away, and one that
     * knows can simply stop filling it.
     */
    public function test_a_filled_honeypot_is_discarded_without_saying_so(): void
    {
        $this->postJson('/v1/contact', [...self::VALID, 'company' => 'Acme Ltd'])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', true);

        Mail::assertNothingSent();
    }

    public function test_an_empty_honeypot_is_an_ordinary_submission(): void
    {
        $this->postJson('/v1/contact', [...self::VALID, 'company' => ''])
            ->assertStatus(200);

        Mail::assertSent(ContactMessage::class);
    }

    /**
     * The limit that does the real work.
     *
     * Every message from the website reaches this endpoint from the website's
     * own server, so the per-IP throttle on the route cannot distinguish one
     * sender from the public. This one is keyed on the address in the form,
     * which holds whichever way the request arrived.
     */
    public function test_one_address_is_limited_however_the_request_arrives(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/contact', self::VALID)->assertStatus(200);
        }

        $this->postJson('/v1/contact', self::VALID)->assertStatus(429);

        Mail::assertSentCount(5);
    }

    /** And it is the address that is limited, not everyone behind one IP. */
    public function test_a_different_sender_is_not_held_back_by_another(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/contact', self::VALID)->assertStatus(200);
        }

        RateLimiter::clear('contact:'.sha1('casey@example.com'));

        $this->postJson('/v1/contact', [...self::VALID, 'email' => 'casey@example.com'])
            ->assertStatus(200);
    }

    /** Case and stray spacing are the same sender, not a way around the limit. */
    public function test_the_sender_limit_is_not_escaped_by_changing_case(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/contact', self::VALID)->assertStatus(200);
        }

        $this->postJson('/v1/contact', [...self::VALID, 'email' => ' DANA@Example.com '])
            ->assertStatus(429);
    }

    /** It is open on purpose: a token would defeat the point of the form. */
    public function test_it_works_without_a_token(): void
    {
        $this->postJson('/v1/contact', self::VALID)->assertStatus(200);
    }

    /*
     * reCAPTCHA.
     *
     * Three things worth holding: that a passed captcha is sent, that a
     * failed one is not, and that the ways of *not getting an answer* from
     * Google are not treated as a failed captcha — because the cost of
     * getting that wrong is that an outage at Google silently closes the
     * only channel the website offers.
     */

    public function test_a_passed_captcha_is_sent(): void
    {
        $this->captchaConfigured(humanVerdict: true);

        $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
            ->assertStatus(200);

        Mail::assertSent(ContactMessage::class);
    }

    public function test_a_failed_captcha_is_refused_against_its_own_field(): void
    {
        $this->captchaConfigured(humanVerdict: false);

        $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['recaptcha_token']]);

        Mail::assertNothingSent();
    }

    public function test_a_missing_token_is_refused_when_the_captcha_is_configured(): void
    {
        $this->captchaConfigured(humanVerdict: true);

        $this->postJson('/v1/contact', self::VALID)
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['recaptcha_token']]);

        Mail::assertNothingSent();
    }

    /**
     * Failing the captcha must not spend the sender's allowance.
     *
     * Otherwise a robot could lock a real person out of the contact form by
     * submitting their address five times and failing the captcha each time.
     */
    public function test_a_failed_captcha_does_not_consume_the_senders_allowance(): void
    {
        config(['clas.recaptcha.secret' => 'test-secret']);

        /*
         * One stub whose answer changes, rather than two calls to
         * captchaConfigured: Http::fake appends, and the first stub that
         * matches is the one that answers, so a later call would never be
         * reached.
         */
        $passes = false;

        Http::fake([
            'www.google.com/recaptcha/*' => function () use (&$passes) {
                return Http::response($passes
                    ? ['success' => true]
                    : ['success' => false, 'error-codes' => ['invalid-input-response']]);
            },
        ]);

        for ($i = 0; $i < 8; $i++) {
            $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
                ->assertStatus(422);
        }

        $passes = true;

        $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
            ->assertStatus(200);

        Mail::assertSentCount(1);
    }

    /** With no secret configured the check is off, not failing. */
    public function test_an_unconfigured_captcha_lets_the_message_through(): void
    {
        config(['clas.recaptcha.secret' => '']);

        // preventStrayRequests would fail the test if it called Google.
        $this->postJson('/v1/contact', self::VALID)->assertStatus(200);

        Mail::assertSent(ContactMessage::class);
    }

    /** An unreachable Google is not a verdict, so it is not a refusal. */
    public function test_an_unreachable_google_does_not_close_the_form(): void
    {
        config(['clas.recaptcha.secret' => 'test-secret']);

        Http::fake([
            'www.google.com/recaptcha/*' => fn () => throw new \RuntimeException('timed out'),
        ]);

        $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
            ->assertStatus(200);

        Mail::assertSent(ContactMessage::class);
    }

    public function test_a_server_error_from_google_does_not_close_the_form(): void
    {
        config(['clas.recaptcha.secret' => 'test-secret']);

        Http::fake(['www.google.com/recaptcha/*' => Http::response('', 503)]);

        $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
            ->assertStatus(200);

        Mail::assertSent(ContactMessage::class);
    }

    /** Neither is a reply that is not the documented shape. */
    public function test_an_unexpected_body_from_google_does_not_close_the_form(): void
    {
        config(['clas.recaptcha.secret' => 'test-secret']);

        Http::fake(['www.google.com/recaptcha/*' => Http::response(['unexpected' => true])]);

        $this->postJson('/v1/contact', [...self::VALID, 'recaptcha_token' => 'a-token'])
            ->assertStatus(200);

        Mail::assertSent(ContactMessage::class);
    }

    /** The honeypot is checked first, so a bot never reaches Google at all. */
    public function test_the_honeypot_is_discarded_without_calling_google(): void
    {
        $this->captchaConfigured(humanVerdict: false);

        $this->postJson('/v1/contact', [...self::VALID, 'company' => 'Acme Ltd'])
            ->assertStatus(200);

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('contact:'.sha1(self::VALID['email']));
        RateLimiter::clear('contact:'.sha1('casey@example.com'));

        parent::tearDown();
    }
}
