<?php

namespace Tests\Feature\Payments;

use App\Services\Payments\MonerisVault;
use App\Services\Payments\PaymentGatewayException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Spending a Moneris vault token.
 *
 * Every request here is faked. A real `res_purchase_cc` cannot be rehearsed:
 * production vault tokens do not exist on Moneris's QA host, so the first
 * genuine call is live money against a real card. What *can* be pinned is
 * the wire format and how each shape of receipt is read, which is where the
 * mistakes would be.
 *
 * The receipt bodies below are the shape the old integration has been
 * parsing for years, kept deliberately literal.
 */
class MonerisVaultTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.moneris.store_id' => 'store5',
            'services.moneris.api_token' => 'yesguy',
            'services.moneris.test_mode' => true,
        ]);
    }

    public function test_it_refuses_to_charge_without_credentials(): void
    {
        config(['services.moneris.store_id' => '', 'services.moneris.api_token' => '']);

        $this->expectException(PaymentGatewayException::class);

        $this->vault()->purchase('key', 'CLAS-USER-1', '9.99', 'order-1');
    }

    /** The document Moneris expects, field for field. */
    public function test_it_posts_the_expected_document(): void
    {
        Http::fake(['*' => Http::response($this->receipt('027', 'APPROVED'))]);

        $this->vault()->purchase('dk_abc', 'CLAS-USER-42', '9.99', 'CLAS-RENW-7');

        Http::assertSent(function ($request) {
            $body = (string) $request->body();

            $this->assertStringContainsString('<store_id>store5</store_id>', $body);
            $this->assertStringContainsString('<api_token>yesguy</api_token>', $body);
            $this->assertStringContainsString('<res_purchase_cc>', $body);
            $this->assertStringContainsString('<data_key>dk_abc</data_key>', $body);
            $this->assertStringContainsString('<cust_id>CLAS-USER-42</cust_id>', $body);
            $this->assertStringContainsString('<amount>9.99</amount>', $body);
            $this->assertStringContainsString('<order_id>CLAS-RENW-7</order_id>', $body);
            // 7 is the e-commerce indicator the old integration has always
            // sent; Moneris prices the transaction on it.
            $this->assertStringContainsString('<crypt_type>7</crypt_type>', $body);

            return true;
        });
    }

    public function test_the_test_host_is_used_in_test_mode(): void
    {
        Http::fake(['*' => Http::response($this->receipt('027', 'APPROVED'))]);

        $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'esqa.moneris.com'));
    }

    public function test_the_live_host_is_used_otherwise(): void
    {
        config(['services.moneris.test_mode' => false]);
        Http::fake(['*' => Http::response($this->receipt('027', 'APPROVED'))]);

        $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'www3.moneris.com'));
    }

    public function test_an_approved_receipt_is_read_as_approved(): void
    {
        Http::fake(['*' => Http::response($this->receipt('027', 'APPROVED           *'))]);

        $result = $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        $this->assertTrue($result->approved);
        $this->assertSame('approved', $result->status);
        $this->assertSame('660123450010690150', $result->reference);
    }

    /** Moneris draws the line at 50, not at zero. */
    public function test_a_code_of_fifty_or_more_is_a_decline(): void
    {
        Http::fake(['*' => Http::response($this->receipt('481', 'DECLINED'))]);

        $result = $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        $this->assertFalse($result->approved);
        $this->assertSame('declined', $result->status);
        $this->assertSame('481', $result->declineCode);
    }

    public function test_forty_nine_is_still_approved(): void
    {
        Http::fake(['*' => Http::response($this->receipt('049', 'APPROVED'))]);

        $this->assertTrue($this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1')->approved);
    }

    /**
     * A literal "null" response code means no decision was reached.
     *
     * That is the string Moneris puts in the field, and the old integration
     * tests for it. Reading it as a decline would mark a subscription failed
     * over a network fault — and the renewal scheduler counts a decline
     * against the attempt cap, so a blip would consume somebody's retry.
     */
    public function test_an_undecided_receipt_is_not_a_decline(): void
    {
        Http::fake(['*' => Http::response($this->receipt('null', 'No response'))]);

        $result = $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        $this->assertFalse($result->approved);
        $this->assertSame('gateway_error', $result->status);
        $this->assertNotSame('declined', $result->status);
    }

    public function test_a_body_that_is_not_a_receipt_is_a_gateway_error(): void
    {
        Http::fake(['*' => Http::response('<html>502 Bad Gateway</html>')]);

        $result = $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        $this->assertFalse($result->approved);
        $this->assertSame('gateway_error', $result->status);
    }

    public function test_a_connection_failure_is_a_gateway_error_not_a_decline(): void
    {
        Http::fake(fn () => throw new \RuntimeException('connection timed out'));

        $result = $this->vault()->purchase('dk', 'CLAS-USER-1', '9.99', 'o1');

        $this->assertFalse($result->approved);
        $this->assertSame('gateway_error', $result->status);
    }

    private function vault(): MonerisVault
    {
        return app(MonerisVault::class);
    }

    private function receipt(string $code, string $message): string
    {
        return '<?xml version="1.0" standalone="yes"?><response><receipt>'
            .'<ReceiptId>CLAS-RENW-7</ReceiptId>'
            .'<ReferenceNum>660123450010690150</ReferenceNum>'
            .'<ResponseCode>'.$code.'</ResponseCode>'
            .'<Message>'.$message.'</Message>'
            .'<TransID>660123450010690150</TransID>'
            .'<Complete>true</Complete>'
            .'</receipt></response>';
    }
}
