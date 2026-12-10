<?php

namespace Tests\Feature\Api\V1;

use App\Mail\OwnerDigest as OwnerDigestMail;
use App\Services\OwnerDigest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The daily note telling a land owner what is waiting for them.
 *
 * The part worth testing hardest is the Accept and Deny buttons. They pointed
 * at a page on the application being retired, so they are rendered only when
 * somewhere is configured to serve them — otherwise the message points at the
 * app, which cannot break.
 */
class OwnerDigestTest extends TestCase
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
            'clas.owner_digest.enabled' => true,
            'clas.owner_digest.booking_window_days' => 7,
            'clas.owner_digest.action_url_base' => null,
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

        $land = DB::table('land')->where('land_id', $this->landId)
            ->first(['owner', 'active', 'source']);
        $this->landBefore = (array) $land;

        // The fixture account owns the listing for the duration, so the
        // digest has somebody to address.
        DB::table('land')->where('land_id', $this->landId)->update([
            'owner' => $this->user->id,
            'active' => 'Y',
            'source' => null,
        ]);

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

    public function test_it_is_off_by_default(): void
    {
        config(['clas.owner_digest.enabled' => false]);
        $this->request(['status' => 'Pending']);

        $this->assertSame([], app(OwnerDigest::class)->due());
    }

    public function test_an_owner_with_a_pending_request_is_told(): void
    {
        $this->request(['status' => 'Pending']);

        $tally = app(OwnerDigest::class)->run();

        $this->assertGreaterThanOrEqual(1, $tally['sent']);

        Mail::assertSent(OwnerDigestMail::class, function (OwnerDigestMail $mail) {
            return count($mail->requests) >= 1;
        });
    }

    public function test_an_owner_with_nothing_waiting_hears_nothing(): void
    {
        $owners = array_column(app(OwnerDigest::class)->due(), 'id');

        $this->assertNotContains((int) $this->user->id, array_map('intval', $owners));
    }

    public function test_an_upcoming_booking_is_included(): void
    {
        $this->request([
            'status' => 'Accepted',
            'request_date' => now()->addDays(3)->format('Y-m-d'),
        ]);

        app(OwnerDigest::class)->run();

        Mail::assertSent(OwnerDigestMail::class, function (OwnerDigestMail $mail) {
            return count($mail->bookings) >= 1;
        });
    }

    /** A booking beyond the window is not yet worth a reminder. */
    public function test_a_booking_outside_the_window_is_not_included(): void
    {
        $this->request([
            'status' => 'Accepted',
            'request_date' => now()->addDays(30)->format('Y-m-d'),
        ]);

        $owners = array_column(app(OwnerDigest::class)->due(), 'id');

        $this->assertNotContains((int) $this->user->id, array_map('intval', $owners));
    }

    /** An inactive listing is not something anybody is managing. */
    public function test_an_inactive_listing_is_ignored(): void
    {
        DB::table('land')->where('land_id', $this->landId)->update(['active' => 'N']);
        $this->request(['status' => 'Pending']);

        $owners = array_column(app(OwnerDigest::class)->due(), 'id');

        $this->assertNotContains((int) $this->user->id, array_map('intval', $owners));
    }

    /**
     * No configured destination means no buttons.
     *
     * They used to point at the old web application. A link that 404s is
     * worse than a sentence telling somebody where to go.
     */
    public function test_the_action_buttons_are_omitted_without_a_destination(): void
    {
        $this->request(['status' => 'Pending']);

        app(OwnerDigest::class)->run();

        Mail::assertSent(OwnerDigestMail::class, function (OwnerDigestMail $mail) {
            $this->assertNull($mail->actionUrlBase);
            $this->assertStringNotContainsString(
                'status=Accepted',
                $mail->render(),
                'A button was rendered with nowhere to point.'
            );
            $this->assertStringContainsString('Open the CLAS app', $mail->render());

            return true;
        });
    }

    public function test_the_action_buttons_return_when_a_destination_is_set(): void
    {
        config(['clas.owner_digest.action_url_base' => 'https://example.test/requests/process']);
        $this->request(['status' => 'Pending']);

        app(OwnerDigest::class)->run();

        Mail::assertSent(OwnerDigestMail::class, function (OwnerDigestMail $mail) {
            $rendered = $mail->render();

            $this->assertStringContainsString('https://example.test/requests/process', $rendered);
            $this->assertStringContainsString('status=Accepted', $rendered);
            $this->assertStringContainsString('status=Declined', $rendered);

            return true;
        });
    }

    public function test_a_dry_run_sends_nothing(): void
    {
        $this->request(['status' => 'Pending']);

        $tally = app(OwnerDigest::class)->run(dryRun: true);

        $this->assertGreaterThanOrEqual(1, $tally['due']);
        $this->assertSame(0, $tally['sent']);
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
            'request_date' => now()->addDays(2)->format('Y-m-d'),
            'status' => 'Pending',
            'people_count' => 1,
            'requested_at' => time(),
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
