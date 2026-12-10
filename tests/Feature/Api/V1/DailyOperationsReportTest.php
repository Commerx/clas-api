<?php

namespace Tests\Feature\Api\V1;

use App\Mail\DailyOperationsReport as DailyOperationsReportMail;
use App\Services\DailyOperationsReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The overnight job report.
 *
 * The Yii version builds its figures as a side effect of doing the work, so
 * it reports on one job and a failure part-way through means no report at all
 * — precisely when one would be useful. This reads the rows the work left
 * behind, so it reports on jobs it does not run.
 */
class DailyOperationsReportTest extends TestCase
{
    private object $user;

    /** @var array<int, int> */
    private array $madeTransactions = [];

    private int $subscriptionId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
            'clas.ops_report_emails' => ['ops@dev.invalid'],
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

        // subscription_transactions carries a foreign key onto
        // user_subscription, so the rows this test writes need a real parent.
        $this->subscriptionId = (int) DB::table('user_subscription')->insertGetId([
            'user_id' => $user->id,
            'subscription_type' => 5,
            'start_date' => now()->subYear()->format('Y-m-d'),
            'expiration_date' => now()->format('Y-m-d'),
            'auto_renew' => 0,
            'gateway' => 'stripe',
            'status' => 'Active',
            'subscription_amount' => '9.99',
            'amount_paid' => '9.99',
            'customer_id' => 'CLAS-USER-'.$user->id,
        ]);

        Mail::fake();
    }

    protected function tearDown(): void
    {
        if ($this->madeTransactions !== []) {
            DB::table('subscription_transactions')->whereIn('id', $this->madeTransactions)->delete();
        }

        if (isset($this->subscriptionId)) {
            DB::table('user_subscription')->where('subscription_id', $this->subscriptionId)->delete();
        }

        parent::tearDown();
    }

    public function test_it_counts_approved_and_declined_renewals_separately(): void
    {
        $this->transaction(['txn_status' => 'APPROVED', 'amount' => '9.99']);
        $this->transaction(['txn_status' => 'APPROVED', 'amount' => '9.99']);
        $this->transaction(['txn_status' => 'DECLINED', 'amount' => '9.99']);

        $report = app(DailyOperationsReport::class)->forDay(now()->format('Y-m-d'));

        $this->assertSame(3, $report['renewals']['attempted']);
        $this->assertSame(2, $report['renewals']['approved']);
        $this->assertSame(1, $report['renewals']['declined']);
        $this->assertSame('19.98', $report['renewals']['taken'], 'Only approved money is taken.');
    }

    /**
     * A purchase made in the app is not an overnight renewal.
     *
     * Both write to the same table; only the scheduler's orders carry the
     * CLAS-RENW prefix, and a report that counted purchases would overstate
     * what the night did.
     */
    public function test_a_purchase_is_not_counted_as_a_renewal(): void
    {
        $this->transaction([
            'txn_status' => 'APPROVED',
            'order_id' => 'CLAS-SUB-'.Str::random(8),
        ]);

        $report = app(DailyOperationsReport::class)->forDay(now()->format('Y-m-d'));

        $this->assertSame(0, $report['renewals']['attempted']);
    }

    public function test_yesterdays_work_is_not_in_todays_report(): void
    {
        $this->transaction([
            'txn_status' => 'APPROVED',
            'created' => now()->subDays(2),
        ]);

        $report = app(DailyOperationsReport::class)->forDay(now()->format('Y-m-d'));

        $this->assertSame(0, $report['renewals']['attempted']);
    }

    public function test_a_named_day_can_be_reported_on(): void
    {
        $this->transaction(['txn_status' => 'APPROVED', 'created' => now()->subDays(2)]);

        $report = app(DailyOperationsReport::class)
            ->forDay(now()->subDays(2)->format('Y-m-d'));

        $this->assertSame(1, $report['renewals']['attempted']);
        $this->assertSame(now()->subDays(2)->format('Y-m-d'), $report['date']);
    }

    public function test_it_is_sent_to_the_configured_addresses(): void
    {
        $this->artisan('clas:send-ops-report')->assertExitCode(0);

        Mail::assertSent(DailyOperationsReportMail::class);
    }

    /**
     * With nobody configured it says so rather than guessing an address.
     *
     * The Yii version hardcodes two individuals, which is how a report keeps
     * going to somebody who has left.
     */
    public function test_it_sends_nothing_when_nobody_is_configured(): void
    {
        config(['clas.ops_report_emails' => []]);

        $this->artisan('clas:send-ops-report')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_a_dry_run_sends_nothing(): void
    {
        $this->artisan('clas:send-ops-report', ['--dry-run' => true])->assertExitCode(0);

        Mail::assertNothingSent();
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function transaction(array $overrides = []): int
    {
        $id = (int) DB::table('subscription_transactions')->insertGetId(array_merge([
            'subscription_id' => $this->subscriptionId,
            'user_id' => $this->user->id,
            'txn_number' => 'probe-'.Str::random(10),
            'order_id' => 'CLAS-RENW-'.$this->subscriptionId.'-USER-'.$this->user->id.'-'.Str::random(6),
            'amount' => '9.99',
            'txn_status' => 'APPROVED',
            'txn_response' => '{}',
            'created' => now(),
        ], $overrides));

        $this->madeTransactions[] = $id;

        return $id;
    }
}
