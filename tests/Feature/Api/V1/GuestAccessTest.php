<?php

namespace Tests\Feature\Api\V1;

use App\Services\GuestAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ending the pre-confirmation grace period.
 *
 * Signup lets a new account work for seven days before its email is
 * confirmed. Nothing closes that window on its own — `allowsGuest()` reads
 * the flag and never the date — so this job is the whole of the mechanism,
 * and until now the only implementation lived in the Yii payments cron.
 *
 * The assertions about `auth_key` are the ones that matter. The token
 * middleware checks the key, the uid pairing and `isBlocked()`; it never
 * re-reads `confirmed_at` or `allow_guest`. So an unconfirmed account holding
 * a live token keeps working no matter what the flags say, and rotating the
 * key is the only thing that actually ends its access.
 */
class GuestAccessTest extends TestCase
{
    /** @var array<int, int> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
        ]);

        try {
            DB::table('user')->limit(1)->get();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if ($this->made !== []) {
            DB::table('user')->whereIn('id', $this->made)->delete();
        }

        parent::tearDown();
    }

    public function test_an_expired_window_ends_and_the_account_is_signed_out(): void
    {
        $id = $this->account(['guest_expiry_at' => time() - 60, 'confirmed_at' => null]);
        $before = $this->keyOf($id);

        app(GuestAccess::class)->run();

        $row = $this->rowOf($id);
        $this->assertSame(0, (int) $row->allow_guest);
        $this->assertNotSame(
            $before,
            $row->auth_key,
            'The key still works, so the account is still in despite the window closing.'
        );
    }

    /**
     * Somebody who confirmed during the window keeps their session.
     *
     * The Yii version rotates every expiring row's key, so a person who
     * confirmed on day three is signed out on day seven and immediately
     * allowed back in. The flag still has to be cleared — it is stale either
     * way — but there is nothing to protect.
     */
    public function test_a_confirmed_account_is_not_signed_out(): void
    {
        $id = $this->account(['guest_expiry_at' => time() - 60, 'confirmed_at' => time() - 3600]);
        $before = $this->keyOf($id);

        app(GuestAccess::class)->run();

        $row = $this->rowOf($id);
        $this->assertSame(0, (int) $row->allow_guest, 'The stale flag should still be cleared.');
        $this->assertSame($before, $row->auth_key, 'A confirmed account was signed out for nothing.');
    }

    public function test_a_window_that_is_still_open_is_left_alone(): void
    {
        $id = $this->account(['guest_expiry_at' => time() + 86400, 'confirmed_at' => null]);
        $before = $this->keyOf($id);

        app(GuestAccess::class)->run();

        $row = $this->rowOf($id);
        $this->assertSame(1, (int) $row->allow_guest);
        $this->assertSame($before, $row->auth_key);
    }

    /**
     * A window of 0 means none was ever set, not one that closed in 1970.
     *
     * The same shape as the `blocked_at = 0` bug: `guest_expiry_at <= now` is
     * true for 0, so a naive date test sweeps up rows that were never given a
     * window and signs those people out.
     */
    public function test_an_unset_window_is_not_treated_as_expired(): void
    {
        foreach ([0, null] as $unset) {
            $id = $this->account(['guest_expiry_at' => $unset, 'confirmed_at' => null]);
            $before = $this->keyOf($id);

            app(GuestAccess::class)->run();

            $row = $this->rowOf($id);
            $this->assertSame(
                1,
                (int) $row->allow_guest,
                'A row with guest_expiry_at '.var_export($unset, true).' was treated as expired.'
            );
            $this->assertSame($before, $row->auth_key);
        }
    }

    public function test_an_account_without_the_flag_is_not_selected(): void
    {
        $id = $this->account([
            'allow_guest' => 0,
            'guest_expiry_at' => time() - 60,
            'confirmed_at' => null,
        ]);

        $due = array_column(app(GuestAccess::class)->due(), 'id');

        $this->assertNotContains($id, array_map('intval', $due));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $id = $this->account(['guest_expiry_at' => time() - 60, 'confirmed_at' => null]);
        $before = $this->keyOf($id);

        $tally = app(GuestAccess::class)->run(dryRun: true);

        $row = $this->rowOf($id);
        $this->assertSame(1, (int) $row->allow_guest);
        $this->assertSame($before, $row->auth_key);
        $this->assertGreaterThan(0, $tally['due']);
        $this->assertSame(0, $tally['ended']);
    }

    public function test_the_command_reports_what_it_did(): void
    {
        $this->account(['guest_expiry_at' => time() - 60, 'confirmed_at' => null]);

        $this->artisan('clas:end-guest-access')
            ->assertExitCode(0);
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function account(array $overrides = []): int
    {
        $now = time();
        $suffix = Str::random(10);

        $id = (int) DB::table('user')->insertGetId(array_merge([
            'username' => 'guest_probe_'.$suffix,
            'email' => 'guest_probe_'.$suffix.'@dev.invalid',
            'password_hash' => bcrypt('probe-password'),
            'auth_key' => Str::random(32),
            'role' => 'LANDOWNER',
            'confirmed_at' => null,
            'allow_guest' => 1,
            'guest_expiry_at' => $now - 60,
            'created_at' => $now,
            'updated_at' => $now,
            'flags' => 0,
        ], $overrides));

        $this->made[] = $id;

        return $id;
    }

    private function rowOf(int $id): object
    {
        return DB::table('user')->where('id', $id)->first();
    }

    private function keyOf(int $id): string
    {
        return (string) $this->rowOf($id)->auth_key;
    }
}
