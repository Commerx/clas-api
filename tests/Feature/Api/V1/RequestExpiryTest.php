<?php

namespace Tests\Feature\Api\V1;

use App\Mail\RequestDecided;
use App\Mail\RequestTimedOut;
use App\Services\RequestExpiry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Closing booking requests nobody answered.
 *
 * The Yii application expires these twice, at 24 hours and at 36, from the
 * same nightly cron. The 24-hour job runs first and always wins, so the
 * 36-hour rule has never fired. One rule here, in `clas.request_expiry_hours`,
 * set to 36 so a request made late in the evening gets a full calendar day.
 *
 * Which message goes out is the interesting part: a listing CLAS imported
 * from a provincial dataset has no owner holding an account, so telling that
 * requester it was "declined by the land owner" would be a lie.
 */
class RequestExpiryTest extends TestCase
{
    private object $user;

    private int $landId;

    private int $otherUserId;

    /** @var array<string, mixed> */
    private array $landBefore = [];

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

        $landId = DB::table('land')->where('land_name', 'Contract Fixture Land')->value('land_id');

        if ($landId === null) {
            $this->markTestSkipped('Fixture listing missing; see tests/Fixtures/v1/README.md.');
        }

        $this->user = $user;
        $this->landId = (int) $landId;
        $this->otherUserId = (int) DB::table('user')->where('id', '!=', $user->id)->value('id');

        // This test moves the fixture listing between owner-managed and
        // imported, so its own values are put back in tearDown.
        $land = DB::table('land')->where('land_id', $this->landId)
            ->first(['source', 'contact_email', 'contact_phone']);
        $this->landBefore = (array) $land;

        $this->clear();

        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->landId)) {
            $this->clear();

            if ($this->landBefore !== []) {
                DB::table('land')->where('land_id', $this->landId)->update($this->landBefore);
            }
        }

        parent::tearDown();
    }

    public function test_a_request_past_the_window_expires_and_the_requester_is_told(): void
    {
        $id = $this->request(['requested_at' => time() - (40 * 3600)]);

        $tally = app(RequestExpiry::class)->run();

        // Scoped to this test's own row. The shared database carries other
        // stale requests, and a global count would make this pass or fail
        // depending on what else is lying around.
        $this->assertSame('Expired', DB::table('requests')->where('request_id', $id)->value('status'));
        $this->assertGreaterThanOrEqual(1, $tally['expired']);
        Mail::assertSent(RequestDecided::class);
    }

    /**
     * An imported listing's requester is told the truth.
     *
     * Nobody could have pressed accept: that owner has no CLAS account. The
     * ordinary decision mail says "declined by the land owner", which would
     * be untrue, so this path sends a different message.
     */
    public function test_an_imported_listing_sends_the_timed_out_message(): void
    {
        $this->makeImported();
        $this->request(['requested_at' => time() - (40 * 3600)]);

        app(RequestExpiry::class)->run();

        Mail::assertSent(RequestTimedOut::class);
        Mail::assertNotSent(RequestDecided::class);
    }

    /**
     * The window in the message is the window in the code.
     *
     * The old template told people it was 48 hours, which matched neither of
     * the two jobs expiring these. A promise that cannot drift is the point
     * of passing it in.
     */
    public function test_the_timed_out_message_states_the_configured_window(): void
    {
        config(['clas.request_expiry_hours' => 36]);
        $this->makeImported();
        $this->request(['requested_at' => time() - (40 * 3600)]);

        app(RequestExpiry::class)->run();

        Mail::assertSent(RequestTimedOut::class, function (RequestTimedOut $mail) {
            $this->assertSame(36, $mail->windowHours);

            return true;
        });
    }

    public function test_a_request_inside_the_window_is_left_alone(): void
    {
        $id = $this->request(['requested_at' => time() - (10 * 3600)]);

        app(RequestExpiry::class)->run();

        $this->assertSame('Pending', DB::table('requests')->where('request_id', $id)->value('status'));
    }

    /**
     * A request with no submission time is not thirty years overdue.
     *
     * `requested_at` holding 0 means it was never written. The same shape as
     * the `blocked_at = 0` bug: a plain age test reads it as 1970 and expires
     * the booking the instant it is made.
     */
    public function test_a_request_with_no_timestamp_is_not_expired(): void
    {
        $id = $this->request(['requested_at' => 0]);

        app(RequestExpiry::class)->run();

        $this->assertSame('Pending', DB::table('requests')->where('request_id', $id)->value('status'));
    }

    public function test_a_request_already_decided_is_not_selected(): void
    {
        $id = $this->request(['requested_at' => time() - (40 * 3600), 'status' => 'Accepted']);

        app(RequestExpiry::class)->run();

        $this->assertSame('Accepted', DB::table('requests')->where('request_id', $id)->value('status'));
    }

    /**
     * The selection itself excludes anything already decided.
     *
     * The test above only proves the row survives, which it would anyway:
     * the update carries its own `status = Pending` guard, so removing the
     * filter from the query leaves that test passing. This one looks at what
     * `due()` returns, which is the thing the filter is responsible for.
     */
    public function test_a_decided_request_is_not_even_selected(): void
    {
        $id = $this->request(['requested_at' => time() - (40 * 3600), 'status' => 'Declined']);

        $selected = array_map(
            static fn (object $row): int => (int) $row->request_id,
            app(RequestExpiry::class)->due(),
        );

        $this->assertNotContains($id, $selected);
    }

    /** A window below an hour switches the sweep off rather than expiring everything. */
    public function test_a_window_below_one_hour_expires_nothing(): void
    {
        config(['clas.request_expiry_hours' => 0]);
        $id = $this->request(['requested_at' => time() - (40 * 3600)]);

        $this->assertSame(0, app(RequestExpiry::class)->run()['expired']);
        $this->assertSame('Pending', DB::table('requests')->where('request_id', $id)->value('status'));
        Mail::assertNothingSent();
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $id = $this->request(['requested_at' => time() - (40 * 3600)]);

        $tally = app(RequestExpiry::class)->run(dryRun: true);

        $this->assertGreaterThanOrEqual(1, $tally['due']);
        $this->assertSame(0, $tally['expired']);
        $this->assertSame('Pending', DB::table('requests')->where('request_id', $id)->value('status'));
        Mail::assertNothingSent();
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function request(array $overrides = []): int
    {
        return (int) DB::table('requests')->insertGetId(array_merge([
            'requester_id' => $this->otherUserId,
            'land_id' => $this->landId,
            'reason' => 'Hunting',
            'request_date' => now()->addDays(10)->format('Y-m-d'),
            'status' => 'Pending',
            'people_count' => 1,
            'requested_at' => time(),
        ], $overrides));
    }

    private function makeImported(): void
    {
        DB::table('land')->where('land_id', $this->landId)->update([
            'source' => 'Provincial dataset',
            'contact_email' => 'lands@dev.invalid',
        ]);
    }

    private function clear(): void
    {
        DB::table('requests')
            ->where('land_id', $this->landId)
            ->where('requester_id', $this->otherUserId)
            ->delete();
    }
}
