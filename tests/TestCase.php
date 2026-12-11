<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Skip unless a Stripe *sandbox* key is configured.
     *
     * For the tests that call Stripe for real. Two prefixes, not one: Stripe
     * has merged standard and restricted keys into a single kind, so a newer
     * account issues `rk_test_` where an older one issued `sk_test_`, for the
     * same thing. Checking only `sk_test_` is how these tests came to skip
     * silently the day the account changed — passing suite, no Stripe
     * coverage, nothing to see in the output.
     *
     * Deliberately hardcoded to `_test_` rather than read from
     * `services.stripe.allowed_key_prefixes`: that list can be widened to a
     * live prefix for a real deployment, and these tests create customers and
     * charge cards. They must never run against a live key, whatever the
     * configuration says.
     */
    /**
     * Detach every card the sandbox customer is holding.
     *
     * Each test that needs a card attaches `pm_card_visa` and none ever
     * removed it, so the fixture customer accumulated one per test per run.
     * In December 2026 it passed Stripe's cap and every Stripe-touching test
     * started failing with "already has the maximum number of payment
     * methods attached" — four thousand of them, and the only way out was
     * deleting the customer.
     *
     * Called from tearDown by the tests that attach. Silent on failure: a
     * tidy-up that breaks the suite when Stripe is unreachable is worse than
     * the mess it prevents.
     */
    protected function detachSandboxCards(int $userId): void
    {
        if (! preg_match('/^(sk|rk)_test_/', (string) config('services.stripe.secret'))) {
            return;
        }

        try {
            $stripe = new \Stripe\StripeClient((string) config('services.stripe.secret'));

            $found = $stripe->customers->search([
                'query' => sprintf("metadata['clas_user_id']:'%d'", $userId),
                'limit' => 1,
            ]);

            if (count($found->data) === 0) {
                return;
            }

            foreach ($stripe->customers->allPaymentMethods($found->data[0]->id, ['limit' => 100]) as $method) {
                $stripe->paymentMethods->detach($method->id);
            }
        } catch (\Throwable) {
            // Nothing here is worth failing a passing test over.
        }
    }

    protected function requireStripeSandbox(): void
    {
        $secret = (string) config('services.stripe.secret');

        if (preg_match('/^(sk|rk)_test_/', $secret) !== 1) {
            $this->markTestSkipped('No Stripe sandbox key configured; see .env.example.');
        }
    }
}
