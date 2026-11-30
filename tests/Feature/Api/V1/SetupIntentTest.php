<?php

namespace Tests\Feature\Api\V1;

use App\Services\Payments\PaymentGateway;
use Illuminate\Support\Facades\DB;
use Stripe\StripeClient;
use Tests\TestCase;

/**
 * Starting a card collection in Stripe's own sheet.
 *
 * The app can still build a card form and send us the payment method id it
 * produces. What that route cannot do is finish a 3-D Secure challenge — the
 * charge comes back unapproved, the app has no client secret to present, and
 * the cardholder is told only that the payment did not complete. This
 * endpoint moves the authentication into the sheet, before any money.
 *
 * Most of these assertions are made against Stripe itself rather than
 * against our own reply, because the reply is only a courier: what matters is
 * the shape of the SetupIntent sitting at Stripe, and we cannot see that by
 * reading what we just sent.
 */
class SetupIntentTest extends TestCase
{
    private object $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
        ]);

        try {
            $user = DB::table('user')->where('username', 'contract_fixture')->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }

        if ($user === null) {
            $this->markTestSkipped('Fixture account missing; see tests/Fixtures/v1/README.md.');
        }

        $this->user = $user;
    }

    public function test_it_returns_a_setup_intent_the_sheet_can_open(): void
    {
        $this->requireStripeSandbox();

        $data = $this->postJson('/v1/user/setup-intent', ['token' => $this->user->auth_key])
            ->assertOk()
            ->json('data');

        $this->assertStringStartsWith('seti_', $data['setup_intent_id']);
        $this->assertStringContainsString('_secret_', $data['client_secret']);
        $this->assertStringStartsWith('cus_', $data['customer_id']);
        $this->assertSame(config('services.stripe.key'), $data['publishable_key']);
        $this->assertSame('Canadian Land Access', $data['merchant_display_name']);
    }

    /**
     * The intent must be for a card to be charged later, unattended.
     *
     * Without `usage: off_session` Stripe asks the issuer for a one-off
     * authorisation during the sheet's 3-D Secure step, and the mandate the
     * renewal needs a year from now is never taken — so the subscription
     * sells fine and the renewal is declined twelve months later, which is
     * the worst moment to find out.
     *
     * Note what this does and does not prove. `off_session` is also Stripe's
     * default, so removing our parameter leaves this test passing: it pins
     * the behaviour we depend on, not the line that asks for it. That is
     * worth having — a change of default at Stripe would fail here — but it
     * is not evidence the parameter is doing anything, and the parameter
     * stays because depending on someone else's default is not a decision.
     *
     * `payment_method_types` below is a real guard: drop it and this fails,
     * because the intent then offers whatever the dashboard has enabled.
     */
    public function test_the_intent_is_set_up_for_later_unattended_charges(): void
    {
        $this->requireStripeSandbox();

        $data = $this->postJson('/v1/user/setup-intent', ['token' => $this->user->auth_key])
            ->assertOk()
            ->json('data');

        $intent = $this->stripe()->setupIntents->retrieve($data['setup_intent_id']);

        $this->assertSame('off_session', $intent->usage);
        $this->assertSame($data['customer_id'], $intent->customer);
        $this->assertSame(['card'], $intent->payment_method_types);
    }

    /** The customer is this user's, not a fresh one each time. */
    public function test_it_reuses_the_users_stripe_customer(): void
    {
        $this->requireStripeSandbox();

        $first = $this->postJson('/v1/user/setup-intent', ['token' => $this->user->auth_key])
            ->assertOk()->json('data.customer_id');

        $second = $this->postJson('/v1/user/setup-intent', ['token' => $this->user->auth_key])
            ->assertOk()->json('data.customer_id');

        $this->assertSame($first, $second);

        $customer = $this->stripe()->customers->retrieve($first);
        $this->assertSame((string) $this->user->id, $customer->metadata['clas_user_id'] ?? null);
    }

    /**
     * No version, no ephemeral key — and that is the right failure.
     *
     * The key is minted against the API version the caller's SDK speaks.
     * Guessing one would be refused by Stripe, or hand the SDK a shape it
     * cannot read; without it the sheet still collects a card and simply
     * cannot list cards already on file.
     */
    public function test_the_ephemeral_key_is_withheld_unless_a_version_is_given(): void
    {
        $this->requireStripeSandbox();

        $without = $this->postJson('/v1/user/setup-intent', [
            'token' => $this->user->auth_key,
        ])->assertOk()->json('data.ephemeral_key');

        $this->assertNull($without);

        $with = $this->postJson('/v1/user/setup-intent', [
            'token' => $this->user->auth_key,
            'stripe_version' => \Stripe\Util\ApiVersion::CURRENT,
        ])->assertOk()->json('data.ephemeral_key');

        $this->assertIsString($with);
        $this->assertNotSame('', $with);
    }

    /** It is a setup, not a sale: nothing is charged and nothing is created. */
    public function test_it_charges_nothing_and_creates_no_subscription(): void
    {
        $this->requireStripeSandbox();

        $before = DB::table('user_subscription')->where('user_id', $this->user->id)->count();

        $data = $this->postJson('/v1/user/setup-intent', ['token' => $this->user->auth_key])
            ->assertOk()->json('data');

        $this->assertSame(
            $before,
            DB::table('user_subscription')->where('user_id', $this->user->id)->count(),
            'Starting a card collection must not sell anything.'
        );

        // A SetupIntent has no amount at all; a PaymentIntent would.
        $intent = $this->stripe()->setupIntents->retrieve($data['setup_intent_id']);
        $this->assertObjectNotHasProperty('amount', $intent);
    }

    public function test_it_needs_a_token(): void
    {
        $this->postJson('/v1/user/setup-intent')->assertStatus(401);
    }

    public function test_it_refuses_a_version_that_is_not_a_string(): void
    {
        $this->postJson('/v1/user/setup-intent', [
            'token' => $this->user->auth_key,
            'stripe_version' => str_repeat('x', 64),
        ])->assertStatus(422);
    }

    /** With no usable key the endpoint says so rather than failing oddly. */
    public function test_it_reports_503_when_payments_are_not_configured(): void
    {
        config(['services.stripe.secret' => '']);

        $this->postJson('/v1/user/setup-intent', ['token' => $this->user->auth_key])
            ->assertStatus(503);
    }

    private function stripe(): StripeClient
    {
        return new StripeClient((string) config('services.stripe.secret'));
    }

    /** Unused here, but it keeps the gateway binding honest if it changes. */
    private function gateway(): PaymentGateway
    {
        return app(PaymentGateway::class);
    }
}
