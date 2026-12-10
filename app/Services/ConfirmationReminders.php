<?php

namespace App\Services;

use App\Mail\ConfirmationReminder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Nudging somebody who signed up and never confirmed their email.
 *
 * Ported from `sendEmailConfirmationReminder()` in the Yii payments cron,
 * with the same three nudges — two, four and six days after signup — and two
 * faults left behind.
 *
 * **A missed run lost the reminder.** The original matches the account's age
 * exactly: `daysDifference == 2 || == 4 || == 6`. A day the cron did not run
 * is a cohort nobody ever nudged. Here the test is `>=`, against a record of
 * what has already been sent, so a missed day costs nothing.
 *
 * **Running twice sent twice.** Nothing recorded what had gone out, so the
 * only thing stopping a second send was not running the command again. A row
 * in `clas_api.confirmation_reminders` is claimed under a unique key before
 * the mail goes.
 *
 * Catching up does not mean catching up on all of them: an account that goes
 * unseen for a week is due for stages 2, 4 and 6 at once, and gets the latest
 * one. The others are recorded as passed so they cannot fire later. Three
 * messages arriving together would read as a fault, which is what it would be.
 *
 * **This cannot run beside the Yii cron**, which is why
 * `clas.confirmation_reminders.enabled` is false by default. That one sends
 * its own reminder and knows nothing about this record, so both running means
 * two of everything.
 */
class ConfirmationReminders
{
    public function __construct(private AuthCodes $codes) {}

    /**
     * Accounts owed a nudge, each with the stage it is owed.
     *
     * @return array<int, object>
     */
    public function due(): array
    {
        if (! config('clas.confirmation_reminders.enabled')) {
            return [];
        }

        $days = array_values(array_filter(array_map(
            'intval',
            (array) config('clas.confirmation_reminders.days'),
        ), static fn (int $d): bool => $d > 0));

        if ($days === []) {
            Log::warning('Confirmation reminders are on but no stages are configured.');

            return [];
        }

        sort($days);
        $now = time();

        $candidates = DB::table('user as u')
            ->leftJoin('profile as p', 'p.user_id', '=', 'u.id')

            // Unconfirmed. 0 is the same "never" as null here, for the same
            // reason blocked_at reads that way — see User::isBlocked().
            ->where(function ($unconfirmed) {
                $unconfirmed->whereNull('u.confirmed_at')
                    ->orWhere('u.confirmed_at', '<=', 0);
            })

            // Still inside the grace period. Past it the account is already
            // shut out, and "confirm before <a date last week>" is worse than
            // saying nothing.
            ->where('u.allow_guest', 1)
            ->where('u.guest_expiry_at', '>', $now)

            // A real signup time. 0 would make every such row old enough for
            // every stage at once.
            ->where('u.created_at', '>', 0)
            ->where('u.created_at', '<=', $now - ($days[0] * 86400))

            ->orderBy('u.id')
            ->get(['u.id', 'u.email', 'u.created_at', 'u.guest_expiry_at', 'p.name'])
            ->all();

        if ($candidates === []) {
            return [];
        }

        $alreadySent = DB::connection('clas_api')
            ->table('confirmation_reminders')
            ->whereIn('user_id', array_column($candidates, 'id'))
            ->get(['user_id', 'day'])
            ->groupBy('user_id');

        $due = [];

        foreach ($candidates as $user) {
            $ageDays = (int) floor(($now - (int) $user->created_at) / 86400);
            $sent = ($alreadySent[$user->id] ?? collect())->pluck('day')->map('intval')->all();

            // The latest stage this account has reached and not been told
            // about. Everything below it is passed, not pending.
            $outstanding = array_values(array_filter(
                $days,
                static fn (int $d): bool => $ageDays >= $d && ! in_array($d, $sent, true),
            ));

            if ($outstanding === []) {
                continue;
            }

            $user->stage = max($outstanding);
            $user->supersedes = array_values(array_filter(
                $outstanding,
                static fn (int $d): bool => $d !== $user->stage,
            ));

            $due[] = $user;
        }

        return $due;
    }

    /**
     * Send them.
     *
     * @return array{due:int, sent:int, superseded:int, failed:int}
     */
    public function run(bool $dryRun = false): array
    {
        $due = $this->due();
        $sent = $superseded = $failed = 0;

        foreach ($due as $user) {
            if ($dryRun) {
                $superseded += count($user->supersedes);

                continue;
            }

            /*
             * Claim every stage this account has reached, in one insert.
             *
             * A plain second run is already stopped a step earlier: `due()`
             * reads the table and skips stages that have rows, so the loop
             * never reaches here. What this guards is the case the test
             * suite cannot stage — two runs overlapping, or two servers —
             * where both read `due()` before either writes. The unique key
             * decides it and the loser skips. Removing this check leaves
             * every test passing, which is why it is written down rather
             * than assumed.
             *
             * `withoutOverlapping()` and `onOneServer()` on the schedule are
             * the first line of defence; this is the one that holds if
             * somebody runs the command by hand while the scheduler is
             * mid-run.
             */
            $claimed = $this->claim($user);

            if (! $claimed) {
                continue;
            }

            $superseded += count($user->supersedes);

            try {
                $code = $this->codes->issue((int) $user->id, AuthCodes::EMAIL_CONFIRMATION);

                Mail::to($user->email)->send(new ConfirmationReminder(
                    name: (string) ($user->name ?: $user->email),
                    code: $code,
                    accessEndsOn: date('M d, Y', (int) $user->guest_expiry_at),
                ));

                $sent++;
            } catch (\Throwable $e) {
                $failed++;

                /*
                 * The claim stands. Releasing it would have the next run try
                 * the same address again, and an address that cannot be
                 * mailed does not improve by being mailed hourly — the
                 * account still has its welcome code and can ask for another
                 * through user/send-confirmation-code.
                 */
                Log::warning('Confirmation reminder could not be sent.', [
                    'user_id' => $user->id,
                    'stage' => $user->stage,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'due' => count($due),
            'sent' => $sent,
            'superseded' => $superseded,
            'failed' => $failed,
        ];
    }

    /** @return bool whether this run is the one that took the stage */
    private function claim(object $user): bool
    {
        $now = now();

        $rows = [[
            'user_id' => (int) $user->id,
            'day' => (int) $user->stage,
            'mailed' => true,
            'sent_at' => $now,
        ]];

        foreach ($user->supersedes as $passed) {
            $rows[] = [
                'user_id' => (int) $user->id,
                'day' => (int) $passed,
                // Recorded, not sent: this stage went by unseen and must not
                // fire later.
                'mailed' => false,
                'sent_at' => $now,
            ];
        }

        $inserted = DB::connection('clas_api')
            ->table('confirmation_reminders')
            ->insertOrIgnore($rows);

        return $inserted > 0;
    }
}
