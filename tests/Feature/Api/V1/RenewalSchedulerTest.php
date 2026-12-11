<?php

namespace Tests\Feature\Api\V1;

use App\Mail\RenewalFailed;
use App\Mail\SubscriptionExpired;
use App\Mail\SubscriptionRenewed;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\StoredCard;
use App\Services\SubscriptionRenewals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The renewal scheduler.
 *
 * Every row these tests create belongs to the fixture account and is removed
 * in tearDown, including the rows deliberately marked as Moneris-owned so
 * that the "never touches the other gateway" assertion has something to
 * check.
 *
 * The charging tests need a real Stripe test card attached, so they skip
 * without a test key.
 */
class RenewalSchedulerTest extends TestCase
{
    private object $user;

    private ?StoredCard $card = null;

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

        if (! DB::getSchemaBuilder()->hasColumn('user_subscription', 'gateway')) {
            $this->markTestSkipped('Run the gateway columns migration first.');
        }

        $this->user = $user;
        $this->clear();

        Mail::fake();
    }

    protected function tearDown(): void
    {
        // Each test here attaches a card; without this the sandbox
        // customer accumulates one per run until Stripe refuses more.
        $this->detachSandboxCards((int) $this->user->id);

        if (isset($this->user)) {
            $this->clear();
        }

        parent::tearDown();
    }

    private function clear(): void
    {
        foreach ([
            'user_subscription' => 'subscription_transactions',
            'wmu_subscription' => 'wmu_subscription_transactions',
            'fishing_lands_subscription' => 'fishing_lands_subscription_transactions',
        ] as $table => $transactions) {
            $key = $table === 'user_subscription' ? 'subscription_id' : 'id';
            $ids = DB::table($table)->where('user_id', $this->user->id)->pluck($key);

            if ($ids->isNotEmpty()) {
                DB::table($transactions)->whereIn('subscription_id', $ids)->delete();
            }

            DB::table($table)->where('user_id', $this->user->id)->delete();
        }
    }

    /** A card Stripe is holding, attached once per test that needs one. */
    private function card(): StoredCard
    {
        $this->requireStripeSandbox();

        return $this->card ??= app(PaymentGateway::class)
            ->rememberCard(User::find($this->user->id), 'pm_card_visa');
    }

    /** A subscription row, due by default. */
    private function subscription(array $overrides = []): int
    {
        return (int) DB::table('user_subscription')->insertGetId(array_merge([
            'user_id' => $this->user->id,
            'subscription_type' => 5,
            'start_date' => now()->subYear()->format('Y-m-d'),
            'expiration_date' => now()->format('Y-m-d'),
            'auto_renew' => 0,
            'gateway' => 'stripe',
            'status' => 'Active',
            'subscription_amount' => '9.99',
            'amount_paid' => '9.99',
            'customer_id' => 'CLAS-USER-'.$this->user->id,
        ], $overrides));
    }

    /** A row as the old application left it: auto-renewing, vault token, no Stripe. */
    private function monerisSubscription(array $overrides = []): int
    {
        return $this->subscription(array_merge([
            'gateway' => 'moneris',
            'auto_renew' => 1,
            'data_key' => 'dk_'.Str::random(12),
            'stripe_payment_method_id' => null,
            'stripe_customer_id' => null,
            'expiration_date' => now()->format('Y-m-d'),
        ], $overrides));
    }

    /** @return array<int, int> */
    private function dueIds(): array
    {
        return array_map(
            static fn (object $row): int => (int) $row->subscription_id,
            $this->renewals()->due(),
        );
    }

    private function renewals(): SubscriptionRenewals
    {
        return app(SubscriptionRenewals::class);
    }

    // ---- the boundary that matters -------------------------------------

    /**
     * A subscription on the other gateway is never touched.
     *
     * This is the assertion the whole coexistence arrangement rests on. A row
     * with NULL or 'moneris' belongs to the Yii cron; charging it here would
     * bill the customer twice, once through each processor.
     */
    public function test_a_moneris_subscription_is_never_touched(): void
    {
        /*
         * Both rows carry a usable Stripe payment method, so the *only*
         * thing keeping this scheduler away from them is the gateway column.
         * Without that they were being excluded by the missing-payment-method
         * check instead, and the assertion below passed for the wrong reason
         * — which the sabotage harness caught.
         *
         * It is also the realistic shape for phase 2: a migrated row has a
         * Stripe payment method and a Moneris data_key at the same time, and
         * only `gateway` says which one owns it.
         */
        $nullGateway = $this->subscription([
            'gateway' => null,
            'auto_renew' => 1,
            'stripe_customer_id' => 'cus_notours',
            'stripe_payment_method_id' => 'pm_notours',
            'data_key' => 'moneris-vault-token',
        ]);

        $moneris = $this->subscription([
            'gateway' => 'moneris',
            'auto_renew' => 1,
            'stripe_customer_id' => 'cus_notours',
            'stripe_payment_method_id' => 'pm_notours',
            'data_key' => 'moneris-vault-token',
        ]);

        $before = [
            $nullGateway => (array) DB::table('user_subscription')->where('subscription_id', $nullGateway)->first(),
            $moneris => (array) DB::table('user_subscription')->where('subscription_id', $moneris)->first(),
        ];

        $tally = $this->renewals()->run();

        $this->assertSame(0, $tally['attempted'], 'Neither row is this scheduler\'s to charge.');

        foreach ($before as $id => $row) {
            $this->assertSame($row, (array) DB::table('user_subscription')
                ->where('subscription_id', $id)->first(),
                'A row owned by the other gateway must be byte-identical afterwards.');
        }

        $this->assertSame(0, DB::table('subscription_transactions')
            ->where('user_id', $this->user->id)->count(),
            'No transaction may be written for another gateway\'s row.');
    }

    /** Nor is one with no Stripe payment method, whatever its gateway says. */
    public function test_a_row_with_no_payment_method_is_not_charged(): void
    {
        $this->subscription(['stripe_payment_method_id' => null]);

        $this->assertSame(0, $this->renewals()->run()['attempted']);
    }

    // ---- charging ------------------------------------------------------

    public function test_a_due_subscription_is_charged_and_extended(): void
    {
        $card = $this->card();

        $id = $this->subscription([
            'stripe_customer_id' => $card->customerId,
            'stripe_payment_method_id' => $card->paymentMethodId,
        ]);

        $tally = $this->renewals()->run();

        $this->assertSame(1, $tally['attempted']);
        $this->assertSame(1, $tally['renewed']);

        $row = DB::table('user_subscription')->where('subscription_id', $id)->first();

        $this->assertSame(now()->addYear()->format('Y-m-d'), $row->expiration_date);
        $this->assertSame(now()->format('Y-m-d'), $row->last_processed);
        $this->assertStringStartsWith('pi_', (string) $row->txn_number);
        $this->assertSame('Active', $row->status);

        // The invariant survives a renewal: still invisible to the old cron.
        $this->assertSame(0, (int) $row->auto_renew);
        $this->assertSame('stripe', $row->gateway);

        $this->assertSame('APPROVED', DB::table('subscription_transactions')
            ->where('subscription_id', $id)->value('txn_status'));

        Mail::assertSent(SubscriptionRenewed::class);
    }

    /**
     * A missed run costs a day, not the renewal.
     *
     * The old cron charged on exactly two dates — the expiry, and seven days
     * later — so a run that did not happen on one of those dates never
     * charged the subscription at all. Three days past expiry is inside the
     * grace window and must be attempted.
     */
    public function test_a_subscription_missed_on_its_expiry_date_is_still_charged(): void
    {
        $card = $this->card();

        $this->subscription([
            'expiration_date' => now()->subDays(3)->format('Y-m-d'),
            'stripe_customer_id' => $card->customerId,
            'stripe_payment_method_id' => $card->paymentMethodId,
        ]);

        $this->assertSame(1, $this->renewals()->run()['renewed'],
            'Three days late is inside the grace window.');
    }

    /** Running twice in a day must not charge twice. */
    public function test_a_second_run_on_the_same_day_charges_nothing(): void
    {
        $card = $this->card();

        $this->subscription([
            'stripe_customer_id' => $card->customerId,
            'stripe_payment_method_id' => $card->paymentMethodId,
        ]);

        $this->assertSame(1, $this->renewals()->run()['renewed']);
        $this->assertSame(0, $this->renewals()->run()['attempted'],
            'The row was renewed, so it is no longer due.');

        $this->assertSame(1, DB::table('subscription_transactions')
            ->where('user_id', $this->user->id)->count());
    }

    /**
     * Attempts are capped, and counted from what was recorded.
     *
     * Two prior attempts for this period are already on file, so a third is
     * not made however many times the command runs.
     */
    public function test_the_attempt_cap_is_honoured(): void
    {
        $id = $this->subscription([
            'expiration_date' => now()->subDays(2)->format('Y-m-d'),
            'stripe_payment_method_id' => 'pm_whatever',
            'stripe_customer_id' => 'cus_whatever',
            'last_processed' => now()->subDay()->format('Y-m-d'),
        ]);

        $orderId = sprintf('CLAS-RENW-%d-USER-%d-%s', $id, $this->user->id,
            now()->subDays(2)->format('Y-m-d'));

        foreach ([1, 2] as $attempt) {
            DB::table('subscription_transactions')->insert([
                'subscription_id' => $id,
                'user_id' => $this->user->id,
                'order_id' => $orderId,
                'txn_number' => '',
                'amount' => '9.99',
                'txn_status' => 'DECLINED',
                'txn_response' => json_encode(['attempt' => $attempt]),
            ]);
        }

        $tally = $this->renewals()->run();

        $this->assertSame(0, $tally['attempted'], 'Two attempts is the cap.');
        $this->assertSame(1, $tally['skipped']);
    }

    // ---- expiry ---------------------------------------------------------

    /**
     * Out of grace, the subscription and its add-ons expire together.
     *
     * The add-ons are the free year of WMU and fishing-lands access that
     * every subscription includes.
     */
    public function test_a_subscription_out_of_grace_expires_with_its_addons(): void
    {
        $id = $this->subscription([
            'expiration_date' => now()->subDays(30)->format('Y-m-d'),
            'stripe_payment_method_id' => 'pm_whatever',
        ]);

        foreach (['wmu_subscription', 'fishing_lands_subscription'] as $table) {
            DB::table($table)->insert([
                'user_id' => $this->user->id,
                'start_date' => now()->subYear()->format('Y-m-d'),
                'expiration_date' => now()->addMonths(6)->format('Y-m-d'),
                'status' => 'Active',
                'subscription_amount' => '0.00',
                'gateway' => 'stripe',
            ]);
        }

        $tally = $this->renewals()->run();

        $this->assertSame(1, $tally['expired']);
        $this->assertSame(0, $tally['attempted'], 'Past grace is not charged.');

        $this->assertSame('Expired', DB::table('user_subscription')
            ->where('subscription_id', $id)->value('status'));

        foreach (['wmu_subscription', 'fishing_lands_subscription'] as $table) {
            $this->assertSame('Expired', DB::table($table)
                ->where('user_id', $this->user->id)->value('status'),
                $table.' should expire with the subscription it came with.');
        }

        Mail::assertSent(SubscriptionExpired::class);
    }

    /** A Moneris row out of grace is left for the other cron to expire. */
    public function test_expiry_does_not_reach_across_gateways(): void
    {
        $id = $this->subscription([
            'gateway' => 'moneris',
            'expiration_date' => now()->subDays(30)->format('Y-m-d'),
        ]);

        $this->assertSame(0, $this->renewals()->run()['expired']);

        $this->assertSame('Active', DB::table('user_subscription')
            ->where('subscription_id', $id)->value('status'));
    }

    /**
     * Widening the gateway list is the whole of retiring the Yii sweep.
     *
     * The previous test pins the default — Stripe only, so the two
     * applications cannot both mail the same person. This one pins what
     * happens the day `SUBSCRIPTION_EXPIRY_GATEWAYS` gains `moneris`: the
     * same sweep, the same grace, the same cascade, now over the rows the
     * old cron used to own. If this needs a second implementation written,
     * something has gone wrong.
     */
    public function test_widening_the_gateway_list_expires_moneris_rows_too(): void
    {
        config(['clas.subscriptions.expiry.gateways' => ['stripe', 'moneris']]);

        $id = $this->subscription([
            'gateway' => 'moneris',
            'expiration_date' => now()->subDays(30)->format('Y-m-d'),
        ]);

        $this->assertSame(1, $this->renewals()->run()['expired']);

        $this->assertSame('Expired', DB::table('user_subscription')
            ->where('subscription_id', $id)->value('status'));
    }

    /**
     * A legacy row carries no gateway at all, and must count as Moneris.
     *
     * Every subscription written before the gateway column existed holds
     * NULL — which is nearly the whole book. A filter that names 'moneris'
     * and forgets NULL would widen to almost nothing.
     */
    public function test_a_null_gateway_counts_as_moneris_when_widened(): void
    {
        config(['clas.subscriptions.expiry.gateways' => ['stripe', 'moneris']]);

        $id = $this->subscription([
            'gateway' => null,
            'expiration_date' => now()->subDays(30)->format('Y-m-d'),
        ]);

        $this->assertSame(1, $this->renewals()->run()['expired']);

        $this->assertSame('Expired', DB::table('user_subscription')
            ->where('subscription_id', $id)->value('status'));
    }

    /** An empty list is a stop switch, not a shorthand for everything. */
    public function test_an_empty_gateway_list_expires_nothing(): void
    {
        config(['clas.subscriptions.expiry.gateways' => []]);

        $id = $this->subscription([
            'expiration_date' => now()->subDays(30)->format('Y-m-d'),
            'stripe_payment_method_id' => 'pm_whatever',
        ]);

        $this->assertSame(0, $this->renewals()->run()['expired']);

        $this->assertSame('Active', DB::table('user_subscription')
            ->where('subscription_id', $id)->value('status'));
    }

    // ---- taking over the Moneris book ------------------------------------

    /** By default this scheduler does not see the old book at all. */
    public function test_a_moneris_row_is_not_selected_by_default(): void
    {
        $id = $this->monerisSubscription();

        $this->assertNotContains($id, $this->dueIds());
    }

    public function test_adding_moneris_to_the_gateway_list_selects_it(): void
    {
        config(['clas.subscriptions.renewal.gateways' => ['stripe', 'moneris']]);
        $id = $this->monerisSubscription();

        $this->assertContains($id, $this->dueIds());
    }

    /** NULL is the legacy value, and nearly the whole book carries it. */
    public function test_a_null_gateway_row_is_selected_as_moneris(): void
    {
        config(['clas.subscriptions.renewal.gateways' => ['stripe', 'moneris']]);
        $id = $this->monerisSubscription(['gateway' => null]);

        $this->assertContains($id, $this->dueIds());
    }

    /** No stored card, nothing to spend — the old cron skips these too. */
    public function test_a_moneris_row_without_a_data_key_is_not_selected(): void
    {
        config(['clas.subscriptions.renewal.gateways' => ['stripe', 'moneris']]);
        $id = $this->monerisSubscription(['data_key' => null]);

        $this->assertNotContains($id, $this->dueIds());
    }

    /**
     * `auto_renew = 1` is what separates the two books.
     *
     * Every row this API creates carries 0 by the coexistence invariant, so
     * a Moneris-looking row with 0 is one of ours and must not be picked up
     * twice.
     */
    public function test_a_moneris_row_that_does_not_auto_renew_is_not_selected(): void
    {
        config(['clas.subscriptions.renewal.gateways' => ['stripe', 'moneris']]);
        $id = $this->monerisSubscription(['auto_renew' => 0]);

        $this->assertNotContains($id, $this->dueIds());
    }

    /**
     * Selected is not charged.
     *
     * Through the changeover the scheduler lists what it would take from the
     * old book so the two can be compared, while the Yii cron is still the
     * one charging. If selection alone were enough to charge, that
     * comparison would double-bill every subscriber in it.
     */
    public function test_a_moneris_row_is_selected_but_not_charged(): void
    {
        config([
            'clas.subscriptions.renewal.gateways' => ['stripe', 'moneris'],
            'clas.subscriptions.renewal.charge_moneris' => false,
        ]);

        $id = $this->monerisSubscription();

        $tally = $this->renewals()->run();

        $this->assertContains($id, $this->dueIds());
        $this->assertSame(0, $tally['renewed']);

        $this->assertSame(
            0,
            DB::table('subscription_transactions')->where('subscription_id', $id)->count(),
            'A charge was attempted against the book the Yii cron still owns.'
        );

        $row = DB::table('user_subscription')->where('subscription_id', $id)->first();
        $this->assertSame('Active', $row->status);
        $this->assertSame(
            now()->format('Y-m-d'),
            substr((string) $row->expiration_date, 0, 10),
            'The subscription was extended without being paid for.'
        );
    }

    /** A declined renewal is recorded and the customer told. */
    public function test_a_declined_renewal_is_recorded_and_notified(): void
    {
        $this->requireStripeSandbox();

        // An attached card that cannot be charged unattended: it wants 3-D
        // Secure, and there is nobody there to provide it.
        $card = app(PaymentGateway::class)
            ->rememberCard(User::find($this->user->id), 'pm_card_authenticationRequired');

        $id = $this->subscription([
            'stripe_customer_id' => $card->customerId,
            'stripe_payment_method_id' => $card->paymentMethodId,
        ]);

        $tally = $this->renewals()->run();

        $this->assertSame(1, $tally['attempted']);
        $this->assertSame(1, $tally['failed']);

        $row = DB::table('user_subscription')->where('subscription_id', $id)->first();

        $this->assertSame('Active', $row->status, 'A decline does not expire it; the grace period does.');
        $this->assertSame(now()->format('Y-m-d'), $row->expiration_date,
            'The term is not extended by a failed charge.');
        $this->assertSame(now()->format('Y-m-d'), $row->last_processed);

        $this->assertNotSame('APPROVED', DB::table('subscription_transactions')
            ->where('subscription_id', $id)->value('txn_status'));

        Mail::assertSent(RenewalFailed::class);
    }

    public function test_the_dry_run_changes_nothing(): void
    {
        $id = $this->subscription([
            'stripe_payment_method_id' => 'pm_whatever',
            'stripe_customer_id' => 'cus_whatever',
        ]);

        $before = (array) DB::table('user_subscription')->where('subscription_id', $id)->first();

        $tally = $this->renewals()->run(dryRun: true);

        $this->assertSame(1, $tally['attempted'], 'It still reports what it would do.');
        $this->assertSame(0, $tally['renewed']);

        $this->assertSame($before, (array) DB::table('user_subscription')
            ->where('subscription_id', $id)->first());

        $this->assertSame(0, DB::table('subscription_transactions')
            ->where('user_id', $this->user->id)->count());

        Mail::assertNothingSent();
    }

    // ---- blocked accounts ----------------------------------------------

    /*
     * Which accounts are due, asserted against due() rather than run().
     *
     * run() would charge a real test card, and the question here is only
     * which rows the query admits — so these assert the selection directly
     * and move no money. The rows carry fake Stripe ids for the same reason:
     * due() only checks that a payment method is present.
     */

    /**
     * A `blocked_at` of 0 is not a blocked account, and this is the costly
     * place to get it wrong: excluded here, a paying subscriber is never
     * charged and simply lapses, having done nothing and been told nothing.
     */
    public function test_a_zero_blocked_at_is_still_due(): void
    {
        $id = $this->subscription([
            'stripe_customer_id' => 'cus_fixture',
            'stripe_payment_method_id' => 'pm_fixture',
        ]);

        DB::table('user')->where('id', $this->user->id)->update(['blocked_at' => 0]);

        try {
            $due = array_map(
                static fn (object $row): int => (int) $row->subscription_id,
                $this->renewals()->due(),
            );

            $this->assertContains($id, $due,
                'The old application reads 0 as not blocked, so this subscriber is live.');
        } finally {
            DB::table('user')->where('id', $this->user->id)
                ->update(['blocked_at' => null]);
        }
    }

    /** And a real block still keeps the card untouched. */
    public function test_a_blocked_account_is_not_due(): void
    {
        $id = $this->subscription([
            'stripe_customer_id' => 'cus_fixture',
            'stripe_payment_method_id' => 'pm_fixture',
        ]);

        DB::table('user')->where('id', $this->user->id)
            ->update(['blocked_at' => now()->timestamp]);

        try {
            $due = array_map(
                static fn (object $row): int => (int) $row->subscription_id,
                $this->renewals()->due(),
            );

            $this->assertNotContains($id, $due,
                'A blocked account must never be charged.');
        } finally {
            DB::table('user')->where('id', $this->user->id)
                ->update(['blocked_at' => null]);
        }
    }
}
