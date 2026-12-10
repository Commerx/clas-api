<?php

namespace Tests\Feature;

use App\Mail\VisitThankYou;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The last lock between a staging deployment and the real mailing list.
 *
 * The dev host runs the same scheduled jobs against a copy of the production
 * database. The scrub rewrites addresses, but it is one SQL script, and it
 * only covers rows that existed when it ran — a fresh import or a
 * hand-restored row puts a live address back within reach of a cron.
 *
 * These use the real mail transport rather than `Mail::fake()`, because a
 * fake never raises `MessageSending` and would make every one of them pass
 * whatever the listener did.
 */
class MailAllowlistTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // array: messages are built and dispatched for real, then collected
        // instead of delivered. Mail::fake() would skip the event entirely.
        config(['mail.default' => 'array']);
        $this->transport()->flush();
    }

    public function test_with_no_allowlist_everything_goes_out(): void
    {
        config(['clas.mail_allowed_domains' => []]);

        Mail::to('anyone@example.com')->send($this->message());

        $this->assertCount(1, $this->transport()->messages());
    }

    public function test_an_allowed_domain_goes_out(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('someone@commerx.com')->send($this->message());

        $this->assertCount(1, $this->transport()->messages());
    }

    public function test_a_customer_address_is_cancelled(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('a.real.person@gmail.com')->send($this->message());

        $this->assertCount(0, $this->transport()->messages());
    }

    /**
     * The scrub's own addresses are blocked too.
     *
     * They reach nobody, but `.invalid` does not resolve, so each one is a
     * hard bounce against the sending domain.
     */
    public function test_a_scrubbed_address_is_cancelled(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('user1234@dev.invalid')->send($this->message());

        $this->assertCount(0, $this->transport()->messages());
    }

    /**
     * One bad recipient cancels the whole message.
     *
     * Dropping just the customer would send something that reads as though
     * it reached everybody it names.
     */
    public function test_a_mixed_message_is_cancelled_entirely(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to(['colleague@commerx.com', 'customer@gmail.com'])->send($this->message());

        $this->assertCount(0, $this->transport()->messages());
    }

    /**
     * A blind copy delivers, so it has to be checked.
     *
     * Bcc is the header somebody adds while debugging and forgets, and it is
     * invisible in the message everybody else reads.
     */
    public function test_a_blind_copy_outside_the_list_cancels_the_message(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('colleague@commerx.com')
            ->bcc('customer@gmail.com')
            ->send($this->message());

        $this->assertCount(0, $this->transport()->messages());
    }

    public function test_a_carbon_copy_outside_the_list_cancels_the_message(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('colleague@commerx.com')
            ->cc('customer@gmail.com')
            ->send($this->message());

        $this->assertCount(0, $this->transport()->messages());
    }

    public function test_the_domain_match_is_case_insensitive(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('Someone@Commerx.COM')->send($this->message());

        $this->assertCount(1, $this->transport()->messages());
    }

    /** A near-miss domain is not a match. */
    public function test_a_lookalike_domain_is_cancelled(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Mail::to('someone@notcommerx.com')->send($this->message());

        $this->assertCount(0, $this->transport()->messages());
    }

    public function test_a_cancelled_message_is_logged(): void
    {
        config(['clas.mail_allowed_domains' => ['commerx.com']]);

        Log::spy();

        Mail::to('customer@gmail.com')->send($this->message());

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'Mail cancelled'))
            ->once();
    }

    private function message(): VisitThankYou
    {
        return new VisitThankYou(requesterName: 'Probe', propertyName: 'Somewhere');
    }

    private function transport(): \Illuminate\Mail\Transport\ArrayTransport
    {
        return Mail::mailer('array')->getSymfonyTransport();
    }
}
