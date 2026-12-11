<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Charging a card Moneris is holding, for the book that has not moved yet.
 *
 * Not a `PaymentGateway`. That interface is about taking a card from a
 * device and holding it; this does one thing — spend a vault token the old
 * application put there years ago — and will be deleted when the last
 * Moneris subscriber lapses or re-enters a card. Implementing five methods
 * to use one, and throwing from the other four, would dress a temporary
 * thing up as a permanent one.
 *
 * **There is no SDK here on purpose.** `res_purchase_cc` is an HTTPS POST of
 * a small XML document; the Moneris PHP SDK vendored into the Yii
 * application is PHP 5-era code that would have to be carried forward and
 * then thrown away. The wire format is the contract, and it is twelve lines.
 *
 * The `data_key` is scoped to the merchant, not to a host, so these charges
 * work from here exactly as they do from the old server — **provided the
 * store has no IP allowlist**. That is the one thing to confirm before the
 * first live run, and it cannot be confirmed from code.
 */
class MonerisVault
{
    /** Moneris treats any response code below 50 as approved. */
    private const APPROVED_BELOW = 50;

    public function isConfigured(): bool
    {
        return $this->storeId() !== '' && $this->apiToken() !== '';
    }

    /**
     * Spend a vault token.
     *
     * `$orderId` must be stable for a given logical charge: it is the only
     * thing that lets a retry after a timeout be recognised rather than
     * taken twice. The old cron puts `time()` in its order id, which
     * guarantees the opposite.
     */
    public function purchase(
        string $dataKey,
        string $customerId,
        string $amount,
        string $orderId,
    ): PaymentResult {
        if (! $this->isConfigured()) {
            throw new PaymentGatewayException('Moneris is not configured on this deployment.');
        }

        $xml = $this->requestXml([
            'data_key' => $dataKey,
            'order_id' => $orderId,
            'cust_id' => $customerId,
            'amount' => $amount,
            'crypt_type' => '7',
        ]);

        try {
            $response = Http::withHeaders(['Content-Type' => 'application/x-www-form-urlencoded'])
                // Moneris identifies the client by user agent, and the old
                // integration has always sent this one.
                ->withUserAgent('PHP NA - 1.0.3')
                ->timeout((int) config('services.moneris.timeout', 20))
                ->send('POST', $this->endpoint(), ['body' => $xml]);
        } catch (\Throwable $e) {
            Log::warning('Moneris charge failed before reaching a decision.', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);

            return new PaymentResult(
                approved: false,
                reference: '',
                status: 'gateway_error',
                message: 'The payment could not be processed. Please try again.',
                raw: ['error' => $e->getMessage()],
            );
        }

        return $this->read($response->body(), $orderId);
    }

    /**
     * Turn a receipt into a result.
     *
     * A null or empty `ResponseCode` is Moneris saying it could not reach a
     * decision — the old code tests for the string "null", which is what
     * that field literally contains. It is not a decline, and treating it as
     * one would mark a subscription failed over a network blip.
     */
    private function read(string $body, string $orderId): PaymentResult
    {
        $receipt = $this->parse($body);

        if ($receipt === null) {
            Log::warning('Moneris returned something that is not a receipt.', [
                'order_id' => $orderId,
                'body' => mb_substr($body, 0, 400),
            ]);

            return new PaymentResult(
                approved: false,
                reference: '',
                status: 'gateway_error',
                message: 'The payment could not be processed. Please try again.',
                raw: ['body' => mb_substr($body, 0, 400)],
            );
        }

        $code = trim((string) ($receipt['ResponseCode'] ?? ''));
        $undecided = $code === '' || strtolower($code) === 'null' || ! is_numeric($code);

        if ($undecided) {
            return new PaymentResult(
                approved: false,
                reference: (string) ($receipt['TransID'] ?? ''),
                status: 'gateway_error',
                message: 'The payment could not be processed. Please try again.',
                raw: $receipt,
            );
        }

        $approved = (int) $code < self::APPROVED_BELOW;

        return new PaymentResult(
            approved: $approved,
            reference: (string) ($receipt['TransID'] ?? ''),
            status: $approved ? 'approved' : 'declined',
            message: (string) ($receipt['Message'] ?? ($approved ? 'Approved' : 'The card was declined.')),
            declineCode: $approved ? null : $code,
            raw: $receipt,
        );
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function requestXml(array $fields): string
    {
        $inner = '';

        foreach ($fields as $name => $value) {
            $inner .= sprintf('<%s>%s</%s>', $name, htmlspecialchars($value, ENT_XML1), $name);
        }

        return sprintf(
            '<?xml version="1.0"?><request><store_id>%s</store_id>'
            .'<api_token>%s</api_token><res_purchase_cc>%s</res_purchase_cc></request>',
            htmlspecialchars($this->storeId(), ENT_XML1),
            htmlspecialchars($this->apiToken(), ENT_XML1),
            $inner,
        );
    }

    /**
     * @return array<string, string>|null
     */
    private function parse(string $body): ?array
    {
        if (trim($body) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($body);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false || ! isset($xml->receipt)) {
            return null;
        }

        $receipt = [];

        foreach ($xml->receipt->children() as $name => $value) {
            $receipt[(string) $name] = trim((string) $value);
        }

        return $receipt === [] ? null : $receipt;
    }

    private function endpoint(): string
    {
        $host = config('services.moneris.test_mode')
            ? 'esqa.moneris.com'
            : 'www3.moneris.com';

        return 'https://'.$host.'/gateway2/servlet/MpgRequest';
    }

    private function storeId(): string
    {
        return trim((string) config('services.moneris.store_id'));
    }

    private function apiToken(): string
    {
        return trim((string) config('services.moneris.api_token'));
    }
}
