<?php

namespace Tests\Feature\Api\V1;

use App\Mail\VisitThankYou;
use App\Services\AppReviewEmails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The thank-you note after a visit.
 *
 * Checkout sets `requests.send_app_review_email` to 1 and the Yii services
 * cron is meant to set it to 2 and send. It never has: 1,292 rows sit at 1
 * going back to July 2024, none has reached 2, and this application keeps
 * adding to the pile.
 *
 * So the window is the part worth testing hardest. Without it the first run
 * of this job mails every visitor since July 2024 to ask how their trip went,
 * which is a worse outcome than the silence it replaces.
 */
class AppReviewEmailTest extends TestCase
{
    private int $landId;

    private int $otherUserId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
            'clas.app_review.within_days' => 7,
        ]);

        try {
            $user = DB::table('user')->where('username', 'contract_fixture')->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }

        if ($user === null) {
            $this->markTestSkipped('Fixture account missing; see tests/Fixtures/v1/README.md.');
        }

        $landId = DB::table('land')->where('land_name', 'Contract Fixture Land')->value('land_id');

        if ($landId === null) {
            $this->markTestSkipped('Fixture listing missing; see tests/Fixtures/v1/README.md.');
        }

        $this->landId = (int) $landId;
        $this->otherUserId = (int) DB::table('user')->where('id', '!=', $user->id)->value('id');

        $this->clear();

        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->landId)) {
            $this->clear();
        }

        parent::tearDown();
    }

    public function test_a_recent_checkout_is_thanked_and_marked_sent(): void
    {
        $id = $this->checkout(['checkedout_datetime' => now()->subDay()]);

        app(AppReviewEmails::class)->run();

        Mail::assertSent(VisitThankYou::class);
        $this->assertSame(
            2,
            (int) DB::table('requests')->where('request_id', $id)->value('send_app_review_email'),
        );
    }

    /**
     * The backlog is left where it is.
     *
     * 1,292 rows are queued from as far back as July 2024. Sending those is
     * the one outcome worse than not sending at all.
     */
    public function test_a_checkout_older_than_the_window_is_not_mailed(): void
    {
        $id = $this->checkout(['checkedout_datetime' => now()->subDays(400)]);

        app(AppReviewEmails::class)->run();

        Mail::assertNotSent(VisitThankYou::class);
        $this->assertSame(
            1,
            (int) DB::table('requests')->where('request_id', $id)->value('send_app_review_email'),
            'An old row must stay queued, not be silently marked sent.'
        );
    }

    public function test_a_checkout_with_no_time_is_not_mailed(): void
    {
        $id = $this->checkout(['checkedout_datetime' => null]);

        app(AppReviewEmails::class)->run();

        Mail::assertNotSent(VisitThankYou::class);
        $this->assertSame(
            1,
            (int) DB::table('requests')->where('request_id', $id)->value('send_app_review_email'),
        );
    }

    public function test_a_row_already_sent_is_not_sent_again(): void
    {
        $this->checkout([
            'checkedout_datetime' => now()->subDay(),
            'send_app_review_email' => 2,
        ]);

        app(AppReviewEmails::class)->run();

        Mail::assertNotSent(VisitThankYou::class);
    }

    public function test_a_row_never_queued_is_not_mailed(): void
    {
        $this->checkout([
            'checkedout_datetime' => now()->subDay(),
            'send_app_review_email' => 0,
        ]);

        app(AppReviewEmails::class)->run();

        Mail::assertNotSent(VisitThankYou::class);
    }

    /**
     * The selection itself skips rows that are not queued.
     *
     * The two tests above only prove no mail goes out, which the claim would
     * ensure on its own — it re-checks the flag, so removing the filter from
     * the query leaves them both passing. This looks at what `due()` returns,
     * which is what the filter is responsible for.
     */
    public function test_due_only_selects_queued_rows(): void
    {
        $sent = $this->checkout([
            'checkedout_datetime' => now()->subDay(),
            'send_app_review_email' => 2,
        ]);
        $never = $this->checkout([
            'checkedout_datetime' => now()->subDay(),
            'send_app_review_email' => 0,
        ]);

        $selected = array_map(
            static fn (object $row): int => (int) $row->request_id,
            app(AppReviewEmails::class)->due(),
        );

        $this->assertNotContains($sent, $selected);
        $this->assertNotContains($never, $selected);
    }

    /** Running twice sends once, because the claim is what selects it. */
    public function test_a_second_run_sends_nothing_further(): void
    {
        $this->checkout(['checkedout_datetime' => now()->subDay()]);

        app(AppReviewEmails::class)->run();
        Mail::assertSentCount(1);

        app(AppReviewEmails::class)->run();
        Mail::assertSentCount(1);
    }

    /** No window means off, not unlimited. */
    public function test_a_window_below_one_day_sends_nothing(): void
    {
        config(['clas.app_review.within_days' => 0]);
        $id = $this->checkout(['checkedout_datetime' => now()->subDay()]);

        app(AppReviewEmails::class)->run();

        Mail::assertNotSent(VisitThankYou::class);
        $this->assertSame(
            1,
            (int) DB::table('requests')->where('request_id', $id)->value('send_app_review_email'),
        );
    }

    public function test_a_dry_run_sends_nothing_and_claims_nothing(): void
    {
        $id = $this->checkout(['checkedout_datetime' => now()->subDay()]);

        $tally = app(AppReviewEmails::class)->run(dryRun: true);

        Mail::assertNothingSent();
        $this->assertGreaterThanOrEqual(1, $tally['due']);
        $this->assertSame(0, $tally['sent']);
        $this->assertSame(
            1,
            (int) DB::table('requests')->where('request_id', $id)->value('send_app_review_email'),
        );
    }

    public function test_the_backlog_is_counted_and_not_sent(): void
    {
        $this->checkout(['checkedout_datetime' => now()->subDays(400)]);

        $this->assertGreaterThanOrEqual(1, app(AppReviewEmails::class)->backlog());
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function checkout(array $overrides = []): int
    {
        return (int) DB::table('requests')->insertGetId(array_merge([
            'requester_id' => $this->otherUserId,
            'land_id' => $this->landId,
            'reason' => 'Hunting',
            'request_date' => now()->subDays(2)->format('Y-m-d'),
            'status' => 'Checked Out',
            'people_count' => 1,
            'requested_at' => time() - 86400,
            'send_app_review_email' => 1,
        ], $overrides));
    }

    private function clear(): void
    {
        DB::table('requests')
            ->where('land_id', $this->landId)
            ->where('requester_id', $this->otherUserId)
            ->delete();
    }
}
