<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ending the grace period a new account gets before confirming its email.
 *
 * Signup sets `allow_guest = 1` and writes `guest_expiry_at` seven days out
 * (`clas.guest_days`), which lets somebody use the app while their
 * confirmation mail sits unread. Nothing expires that window on its own:
 * `allowsGuest()` reads the flag and never looks at the date, so until a job
 * clears the flag the grace period does not end.
 *
 * Ported from `blockLoginForUnverifiedUsers()` in the Yii application's
 * `commands/PaymentsController.php`, which is the only thing that has ever
 * done this.
 *
 * **Rotating `auth_key` is the enforcement, not a side effect.** The token
 * middleware checks the key, the uid pairing and `isBlocked()` — it never
 * re-reads `confirmed_at` or `allow_guest`. So an unconfirmed account holding
 * a live token keeps working regardless of either flag, and clearing
 * `allow_guest` alone would do nothing until they next signed in. Issuing a
 * new key is what actually ends the session and sends them back to a login
 * that will refuse them.
 *
 * Two things here that the Yii version does not do:
 *
 * **A confirmed account is not signed out.** The original rotates every
 * expiring row's key, so somebody who confirmed their address on day three is
 * still kicked out on day seven for no reason — they would pass the login
 * check immediately afterwards. Here the flag is cleared either way and the
 * key is rotated only for accounts that are still unconfirmed, which is the
 * only case where the key is doing any work.
 *
 * **A missing window is not treated as an expired one.** `guest_expiry_at <=
 * now` is true for 0 and for null, so a row that never had a window set would
 * be swept up by the date test. The same shape as the `blocked_at = 0` bug:
 * a column that means "unset" reads as "long past" to a naive comparison.
 */
class GuestAccess
{
    /**
     * Accounts whose grace period has run out and still hold the flag.
     *
     * @return array<int, object>
     */
    public function due(): array
    {
        return DB::table('user')
            ->where('allow_guest', 1)

            /*
             * A real window, in the past.
             *
             * `> 0` is the guard that matters: 0 means no window was ever
             * written, not one that closed in 1970, and the date test alone
             * would sweep those rows up and sign those people out.
             *
             * The null check beside it does no work — SQL compares NULL to a
             * number as NULL, so those rows are excluded by the date test
             * already — and removing it leaves every test passing. It stays
             * because the two unset shapes should read alike here, but it is
             * documentation, not a guard.
             */
            ->whereNotNull('guest_expiry_at')
            ->where('guest_expiry_at', '>', 0)
            ->where('guest_expiry_at', '<=', time())

            ->orderBy('id')
            ->get(['id', 'email', 'confirmed_at', 'guest_expiry_at'])
            ->all();
    }

    /**
     * Close the window on everyone it has run out for.
     *
     * @return array{due:int, ended:int, signed_out:int}
     */
    public function run(bool $dryRun = false): array
    {
        $due = $this->due();
        $signedOut = 0;

        foreach ($due as $user) {
            // Only an unconfirmed account has anything to be signed out of:
            // a confirmed one passes the login check anyway, so rotating its
            // key would cost the person a session and buy nothing.
            $stillUnconfirmed = (int) ($user->confirmed_at ?? 0) <= 0;

            if ($stillUnconfirmed) {
                $signedOut++;
            }

            if ($dryRun) {
                continue;
            }

            $changes = ['allow_guest' => 0, 'updated_at' => time()];

            if ($stillUnconfirmed) {
                $changes['auth_key'] = Str::random(32);
            }

            DB::table('user')->where('id', $user->id)->update($changes);
        }

        return [
            'due' => count($due),
            'ended' => $dryRun ? 0 : count($due),
            'signed_out' => $dryRun ? 0 : $signedOut,
        ];
    }
}
