<?php

namespace Tests\Feature\Api\V1;

use App\Mail\ConfirmationReminder;
use App\Services\ConfirmationReminders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Nudging accounts that signed up and never confirmed.
 *
 * The Yii version matches the account's age exactly — day 2, 4 or 6 — and
 * keeps no record, so a missed run loses a cohort and a double run sends
 * twice. Both faults are what these tests are mostly about.
 *
 * The catch-up behaviour is the subtle one. An account nobody looked at for a
 * week is due for all three stages at once; it gets the latest, and the
 * others are recorded as passed so they cannot fire afterwards. Three
 * identical nudges arriving together would read as a bug, because it is one.
 */
class ConfirmationReminderTest extends TestCase
{
    /** @var array<int, int> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
            'clas.confirmation_reminders.enabled' => true,
            'clas.confirmation_reminders.days' => [2, 4, 6],
        ]);

        try {
            DB::table('user')->limit(1)->get();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }

        Mail::fake();
    }

    protected function tearDown(): void
    {
        if ($this->made !== []) {
            DB::connection('clas_api')->table('confirmation_reminders')
                ->whereIn('user_id', $this->made)->delete();
            DB::connection('clas_api')->table('auth_codes')
                ->whereIn('user_id', $this->made)->delete();
            DB::table('user')->whereIn('id', $this->made)->delete();
        }

        parent::tearDown();
    }

    /**
     * The default is off, and it matters that it is.
     *
     * The Yii payments cron sends the same nudge and knows nothing about the
     * record this keeps, so both running means two of every message.
     */
    public function test_it_is_off_by_default(): void
    {
        config(['clas.confirmation_reminders.enabled' => false]);
        $this->account(['created_at' => time() - (3 * 86400)]);

        $this->assertSame([], app(ConfirmationReminders::class)->due());

        app(ConfirmationReminders::class)->run();
        Mail::assertNothingSent();
    }

    public function test_an_account_three_days_old_is_nudged_at_stage_two(): void
    {
        $id = $this->account(['created_at' => time() - (3 * 86400)]);

        $tally = app(ConfirmationReminders::class)->run();

        $this->assertSame(1, $tally['sent']);
        Mail::assertSent(ConfirmationReminder::class);

        $rows = $this->remindersFor($id);
        $this->assertSame([2], array_keys($rows));
        $this->assertSame(1, (int) $rows[2]->mailed);
    }

    /**
     * A missed week gets one message, not three.
     *
     * The stages it slept through are recorded as passed so they cannot fire
     * on a later run.
     */
    public function test_an_account_overdue_for_every_stage_gets_only_the_latest(): void
    {
        $id = $this->account(['created_at' => time() - (9 * 86400)]);

        $tally = app(ConfirmationReminders::class)->run();

        $this->assertSame(1, $tally['sent']);
        $this->assertSame(2, $tally['superseded']);
        Mail::assertSentCount(1);

        $rows = $this->remindersFor($id);
        $this->assertSame([2, 4, 6], array_keys($rows));
        $this->assertSame(0, (int) $rows[2]->mailed, 'Stage 2 was passed, not sent.');
        $this->assertSame(0, (int) $rows[4]->mailed, 'Stage 4 was passed, not sent.');
        $this->assertSame(1, (int) $rows[6]->mailed, 'Stage 6 is the one that should go out.');
    }

    public function test_a_second_run_sends_nothing_further(): void
    {
        $this->account(['created_at' => time() - (3 * 86400)]);

        app(ConfirmationReminders::class)->run();
        Mail::assertSentCount(1);

        app(ConfirmationReminders::class)->run();
        Mail::assertSentCount(1);
    }

    /** The next stage still arrives once the account is old enough. */
    public function test_the_next_stage_is_sent_when_it_comes_due(): void
    {
        $id = $this->account(['created_at' => time() - (3 * 86400)]);
        app(ConfirmationReminders::class)->run();

        // Four days later, without having confirmed.
        DB::table('user')->where('id', $id)->update(['created_at' => time() - (5 * 86400)]);

        app(ConfirmationReminders::class)->run();

        Mail::assertSentCount(2);
        $this->assertSame([2, 4], array_keys($this->remindersFor($id)));
    }

    public function test_a_confirmed_account_is_not_nudged(): void
    {
        $this->account(['created_at' => time() - (3 * 86400), 'confirmed_at' => time()]);

        $this->assertSame([], app(ConfirmationReminders::class)->due());
    }

    /** 0 is the same "never confirmed" as null, as everywhere else here. */
    public function test_a_zero_confirmed_at_counts_as_unconfirmed(): void
    {
        $this->account(['created_at' => time() - (3 * 86400), 'confirmed_at' => 0]);

        $this->assertCount(1, app(ConfirmationReminders::class)->due());
    }

    /**
     * Past the grace period there is nothing useful to say.
     *
     * "Confirm before <a date last week>" is worse than silence, and the
     * account is already shut out.
     */
    public function test_an_account_past_its_grace_period_is_not_nudged(): void
    {
        $this->account([
            'created_at' => time() - (3 * 86400),
            'guest_expiry_at' => time() - 3600,
        ]);

        $this->assertSame([], app(ConfirmationReminders::class)->due());
    }

    public function test_an_account_with_no_signup_time_is_not_nudged(): void
    {
        $this->account(['created_at' => 0]);

        $this->assertSame([], app(ConfirmationReminders::class)->due());
    }

    public function test_an_account_too_new_is_not_nudged(): void
    {
        $this->account(['created_at' => time() - 3600]);

        $this->assertSame([], app(ConfirmationReminders::class)->due());
    }

    /** The message carries a fresh code and the date access ends. */
    public function test_the_message_carries_a_code_and_the_cutoff(): void
    {
        $endsAt = time() + (4 * 86400);
        $this->account(['created_at' => time() - (3 * 86400), 'guest_expiry_at' => $endsAt]);

        app(ConfirmationReminders::class)->run();

        Mail::assertSent(ConfirmationReminder::class, function (ConfirmationReminder $mail) use ($endsAt) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', $mail->code);
            $this->assertSame(date('M d, Y', $endsAt), $mail->accessEndsOn);

            return true;
        });
    }

    public function test_a_dry_run_records_nothing(): void
    {
        $id = $this->account(['created_at' => time() - (3 * 86400)]);

        $tally = app(ConfirmationReminders::class)->run(dryRun: true);

        $this->assertSame(1, $tally['due']);
        $this->assertSame(0, $tally['sent']);
        $this->assertSame([], $this->remindersFor($id));
        Mail::assertNothingSent();
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function account(array $overrides = []): int
    {
        $now = time();
        $suffix = Str::random(10);

        $id = (int) DB::table('user')->insertGetId(array_merge([
            'username' => 'nudge_probe_'.$suffix,
            'email' => 'nudge_probe_'.$suffix.'@dev.invalid',
            'password_hash' => bcrypt('probe-password'),
            'auth_key' => Str::random(32),
            'role' => 'LANDOWNER',
            'confirmed_at' => null,
            'allow_guest' => 1,
            'guest_expiry_at' => $now + (4 * 86400),
            'created_at' => $now,
            'updated_at' => $now,
            'flags' => 0,
        ], $overrides));

        $this->made[] = $id;

        return $id;
    }

    /** @return array<int, object> keyed by stage */
    private function remindersFor(int $userId): array
    {
        return DB::connection('clas_api')
            ->table('confirmation_reminders')
            ->where('user_id', $userId)
            ->orderBy('day')
            ->get()
            ->keyBy('day')
            ->all();
    }
}
