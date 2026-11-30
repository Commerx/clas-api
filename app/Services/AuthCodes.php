<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The short codes that replace the old web application's emailed links.
 *
 * Password reset and email confirmation used to end on a page of the Yii
 * application: the mail carried a 32-character code in a URL, and that page
 * consumed it. That application is being retired, and nothing in this one
 * consumed those codes — so both flows would have stopped working outright,
 * confirmation most seriously of all, since an unconfirmed account cannot log
 * in and so a new signup would have had no way to finish.
 *
 * These codes are typed into the app instead, which is why they are six
 * digits rather than 32 characters, and why everything below exists: a code a
 * person can type is a code an attacker can guess, so it is short-lived,
 * single-use, capped at a handful of wrong guesses, and stored only as a
 * keyed hash.
 *
 * Codes live in this application's own schema, never the shared `token`
 * table — see the migration for why that distinction is load-bearing rather
 * than tidiness.
 */
class AuthCodes
{
    public const PASSWORD_RESET = 'password_reset';

    public const EMAIL_CONFIRMATION = 'email_confirmation';

    /** Verification outcomes. */
    public const OK = 'ok';

    public const INVALID = 'invalid';

    public const LOCKED = 'locked';

    private const TABLE = 'auth_codes';

    /**
     * Issue a code, replacing whatever the user held for this purpose.
     *
     * Returns the code in the clear — the only time it exists in that form.
     * The caller mails it and keeps no copy; nothing can read it back
     * afterwards, including us, which is the point.
     */
    public function issue(int $userId, string $purpose): string
    {
        $code = $this->fresh();
        $now = now();

        /*
         * An upsert rather than delete-then-insert. The unique key makes
         * these the same outcome, but one statement cannot leave the user
         * with no code at all if it fails halfway, and two can.
         */
        $this->table()->upsert(
            [[
                'user_id' => $userId,
                'purpose' => $purpose,
                'code_hash' => $this->hash($userId, $purpose, $code),
                'expires_at' => $now->copy()->addSeconds($this->lifetime($purpose)),
                'attempts' => 0,
                'created_at' => $now,
            ]],
            ['user_id', 'purpose'],
            ['code_hash', 'expires_at', 'attempts', 'created_at'],
        );

        return $code;
    }

    /**
     * Check a code and spend it.
     *
     * A correct code is deleted as it is accepted, so it cannot be used
     * twice — which matters most for password reset, where the second use
     * would be by whoever read the email later.
     *
     * Returns OK, LOCKED, or INVALID. INVALID deliberately covers a wrong
     * code, an expired code and no code at all: the caller cannot tell them
     * apart and so cannot tell a stranger whether an address has an account.
     */
    public function verify(int $userId, string $purpose, string $code): string
    {
        $row = $this->table()
            ->where('user_id', $userId)
            ->where('purpose', $purpose)
            ->first();

        if ($row === null) {
            return self::INVALID;
        }

        if ((int) $row->attempts >= $this->maxAttempts()) {
            return self::LOCKED;
        }

        if (now()->greaterThan($row->expires_at)) {
            // Expired codes are cleared rather than left to be guessed at.
            $this->forget($userId, $purpose);

            return self::INVALID;
        }

        if (! hash_equals((string) $row->code_hash, $this->hash($userId, $purpose, $code))) {
            $this->table()
                ->where('user_id', $userId)
                ->where('purpose', $purpose)
                ->increment('attempts');

            return self::INVALID;
        }

        $this->forget($userId, $purpose);

        return self::OK;
    }

    /** Drop a user's code for this purpose, used or abandoned. */
    public function forget(int $userId, string $purpose): void
    {
        $this->table()
            ->where('user_id', $userId)
            ->where('purpose', $purpose)
            ->delete();
    }

    /**
     * The stored form of a code.
     *
     * An HMAC keyed by the application key, not a password hash: six digits
     * is a small enough space that any unkeyed digest of it can be reversed
     * by hashing all million. The user id and purpose are inside the HMAC so
     * a code is bound to both — a confirmation code cannot be replayed as a
     * password reset, and one person's code is not another's.
     */
    private function hash(int $userId, string $purpose, string $code): string
    {
        return hash_hmac(
            'sha256',
            $purpose.':'.$userId.':'.$code,
            (string) config('app.key'),
        );
    }

    /** A zero-padded code of the configured length, from a CSPRNG. */
    private function fresh(): string
    {
        $length = max(4, (int) config('clas.auth_codes.length', 6));

        return str_pad(
            (string) random_int(0, (10 ** $length) - 1),
            $length,
            '0',
            STR_PAD_LEFT,
        );
    }

    /**
     * How long this kind of code lasts.
     *
     * The same two values the emailed links used, so switching from a link to
     * a code did not quietly change how long people have to act.
     */
    private function lifetime(string $purpose): int
    {
        return (int) match ($purpose) {
            self::PASSWORD_RESET => config('clas.recover_within'),
            self::EMAIL_CONFIRMATION => config('clas.confirm_within'),
            default => 3600,
        };
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('clas.auth_codes.max_attempts', 5));
    }

    private function table()
    {
        return DB::connection('clas_api')->table(self::TABLE);
    }
}
