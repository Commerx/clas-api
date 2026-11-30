<?php

namespace Tests\Feature\Api\V1;

use App\Mail\ConfirmEmail;
use App\Mail\ResetPassword;
use App\Services\AuthCodes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Password reset and email confirmation, now that the app finishes both.
 *
 * These two flows used to end on a page of the Yii application: this API
 * issued a code into the shared `token` table and that page consumed it.
 * Nothing here consumed them, so retiring that site would have stopped both
 * outright — confirmation worst of all, since an unconfirmed account is
 * refused at login.
 *
 * Most of what is asserted below is about a code being guessable. Six digits
 * is a million possibilities, which is only safe because the code is
 * single-use, short-lived, capped at five wrong guesses, and stored as a
 * keyed hash rather than in the clear. Each of those is a test, because each
 * of them is the only thing standing between a typeable code and a
 * brute-forced account.
 */
class AuthCodeTest extends TestCase
{
    private object $user;

    private string $originalHash;

    private string $originalAuthKey;

    private ?int $originalConfirmedAt;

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

        $this->user = $user;
        $this->originalHash = (string) $user->password_hash;
        $this->originalAuthKey = (string) $user->auth_key;
        $this->originalConfirmedAt = $user->confirmed_at === null ? null : (int) $user->confirmed_at;

        $this->codes()->delete();

        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->user)) {
            // The fixture account is shared with every other test in the
            // suite, and this one changes its password and its auth_key.
            DB::table('user')->where('id', $this->user->id)->update([
                'password_hash' => $this->originalHash,
                'auth_key' => $this->originalAuthKey,
                'confirmed_at' => $this->originalConfirmedAt,
            ]);

            $this->codes()->delete();
        }

        parent::tearDown();
    }

    // ---- reset -----------------------------------------------------------

    public function test_forgot_password_issues_a_code_and_mails_it(): void
    {
        $this->post('/v1/security/forgot-password', ['email' => $this->user->email])
            ->assertStatus(200);

        $this->assertSame(1, $this->codes()->where('purpose', AuthCodes::PASSWORD_RESET)->count());

        Mail::assertSent(ResetPassword::class, function (ResetPassword $mail) {
            // Six digits, and the mail carries them. A link here would mean
            // the old web application is still in the loop.
            $this->assertMatchesRegularExpression('/^\d{6}$/', $mail->code);

            return true;
        });
    }

    /**
     * The stored form is a hash, not the code.
     *
     * Without this the table is a list of working password resets, and a
     * read-only leak of it is every live reset code at once.
     */
    public function test_the_code_is_not_stored_in_the_clear(): void
    {
        $code = $this->issue(AuthCodes::PASSWORD_RESET);

        $row = $this->codes()->where('purpose', AuthCodes::PASSWORD_RESET)->first();

        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame(64, strlen((string) $row->code_hash), 'Expected a sha256 HMAC.');

        // Nor is it recoverable by hashing the code the obvious ways.
        $this->assertNotSame(hash('sha256', $code), $row->code_hash);
        $this->assertNotSame(md5($code), $row->code_hash);
    }

    public function test_the_right_code_changes_the_password(): void
    {
        $code = $this->issue(AuthCodes::PASSWORD_RESET);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(200);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');

        $this->assertTrue(password_verify('a-brand-new-password', $after));
        $this->assertFalse(password_verify('a-brand-new-password', $this->originalHash));
    }

    /**
     * A reset signs every device out.
     *
     * Both applications authenticate by `user.auth_key`, so leaving it alone
     * would let whoever prompted the reset carry on using the account.
     */
    public function test_a_reset_rotates_the_auth_key(): void
    {
        $code = $this->issue(AuthCodes::PASSWORD_RESET);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(200);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('auth_key');

        $this->assertNotSame($this->originalAuthKey, $after, 'The old token still works.');
        $this->assertSame(32, strlen($after));
    }

    public function test_a_code_works_only_once(): void
    {
        $code = $this->issue(AuthCodes::PASSWORD_RESET);

        $body = [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ];

        $this->post('/v1/security/reset-password', $body)->assertStatus(200);

        // Whoever reads the email later must not be able to reuse it.
        $this->post('/v1/security/reset-password', $body + ['new_password' => 'later-password'])
            ->assertStatus(422);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');
        $this->assertFalse(password_verify('later-password', $after));
    }

    public function test_a_wrong_code_is_refused_and_counted(): void
    {
        $this->issue(AuthCodes::PASSWORD_RESET);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => '000000',
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(422);

        $this->assertSame(
            1,
            (int) $this->codes()->where('purpose', AuthCodes::PASSWORD_RESET)->value('attempts'),
            'A wrong guess that is not counted is an unlimited number of guesses.'
        );

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');
        $this->assertSame($this->originalHash, $after);
    }

    public function test_the_code_dies_after_too_many_wrong_attempts(): void
    {
        $code = $this->issue(AuthCodes::PASSWORD_RESET);
        $max = (int) config('clas.auth_codes.max_attempts');

        for ($i = 0; $i < $max; $i++) {
            $this->post('/v1/security/reset-password', [
                'email' => $this->user->email,
                'code' => str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'new_password' => 'a-brand-new-password',
            ])->assertStatus(422);
        }

        // Even the correct code is now refused: the code is spent, not the
        // guess budget for this request.
        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(429);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');
        $this->assertSame($this->originalHash, $after);
    }

    public function test_an_expired_code_is_refused(): void
    {
        $code = $this->issue(AuthCodes::PASSWORD_RESET);

        $this->codes()
            ->where('purpose', AuthCodes::PASSWORD_RESET)
            ->update(['expires_at' => now()->subSecond()]);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(422);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');
        $this->assertSame($this->originalHash, $after);
    }

    /**
     * An unknown address answers exactly as a wrong code does.
     *
     * forgot-password is careful not to disclose whether an address is
     * registered; it would be pointless if this endpoint gave it away.
     */
    public function test_an_unknown_address_is_indistinguishable_from_a_wrong_code(): void
    {
        $this->issue(AuthCodes::PASSWORD_RESET);

        $wrongCode = $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => '000000',
            'new_password' => 'a-brand-new-password',
        ]);

        $noAccount = $this->post('/v1/security/reset-password', [
            'email' => 'nobody-at-all@dev.invalid',
            'code' => '000000',
            'new_password' => 'a-brand-new-password',
        ]);

        $wrongCode->assertStatus(422);
        $noAccount->assertStatus(422);

        $this->assertSame(
            $wrongCode->json('error'),
            $noAccount->json('error'),
            'The two answers differ, so this endpoint reveals which addresses have accounts.'
        );
    }

    /**
     * A confirmation code cannot be spent as a password reset.
     *
     * What this actually pins is that the two purposes are separate stores —
     * the lookup is by (user, purpose), so a confirmation code is simply not
     * found when a reset is being verified. Removing the purpose from the
     * HMAC leaves this test passing, which is why the next one exists.
     * Without either, the longer-lived confirmation code would double as a
     * 24-hour password reset.
     */
    public function test_a_confirmation_code_cannot_reset_a_password(): void
    {
        $code = $this->issue(AuthCodes::EMAIL_CONFIRMATION);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(422);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');
        $this->assertSame($this->originalHash, $after);
    }

    /**
     * The purpose is inside the hash, not just in the lookup.
     *
     * Moving a stored code to the other purpose is what a tampered row, or a
     * future refactor that looked codes up by value alone, would amount to.
     * The same six digits must not verify, and they do not, because the
     * purpose is part of what was hashed. This is the test the previous one
     * only appeared to be.
     */
    public function test_a_code_does_not_survive_being_moved_to_another_purpose(): void
    {
        $code = $this->issue(AuthCodes::EMAIL_CONFIRMATION);

        $this->codes()
            ->where('purpose', AuthCodes::EMAIL_CONFIRMATION)
            ->update(['purpose' => AuthCodes::PASSWORD_RESET]);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $code,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(422);

        $after = (string) DB::table('user')->where('id', $this->user->id)->value('password_hash');
        $this->assertSame($this->originalHash, $after);
    }

    // ---- confirmation ----------------------------------------------------

    public function test_the_right_code_confirms_the_account(): void
    {
        DB::table('user')->where('id', $this->user->id)->update(['confirmed_at' => null]);

        $code = $this->issue(AuthCodes::EMAIL_CONFIRMATION);

        $this->post('/v1/user/confirm-email', [
            'email' => $this->user->email,
            'code' => $code,
        ])->assertStatus(200);

        $this->assertNotNull(
            DB::table('user')->where('id', $this->user->id)->value('confirmed_at')
        );
    }

    public function test_confirming_twice_is_not_an_error(): void
    {
        DB::table('user')->where('id', $this->user->id)->update(['confirmed_at' => time()]);

        $this->post('/v1/user/confirm-email', [
            'email' => $this->user->email,
            'code' => '000000',
        ])->assertStatus(200);
    }

    public function test_a_wrong_confirmation_code_leaves_the_account_unconfirmed(): void
    {
        DB::table('user')->where('id', $this->user->id)->update(['confirmed_at' => null]);

        $this->issue(AuthCodes::EMAIL_CONFIRMATION);

        $this->post('/v1/user/confirm-email', [
            'email' => $this->user->email,
            'code' => '000000',
        ])->assertStatus(422);

        $this->assertNull(
            DB::table('user')->where('id', $this->user->id)->value('confirmed_at')
        );
    }

    public function test_resending_confirmation_mails_a_code(): void
    {
        DB::table('user')->where('id', $this->user->id)->update(['confirmed_at' => null]);

        $this->post('/v1/user/send-confirmation-code', ['email' => $this->user->email])
            ->assertStatus(200);

        Mail::assertSent(ConfirmEmail::class, function (ConfirmEmail $mail) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', $mail->code);

            return true;
        });
    }

    /**
     * Issuing replaces, so only the newest code works.
     *
     * Otherwise every reset mail ever sent to an address stays usable until
     * it expires, and one old message is a working reset.
     */
    public function test_a_new_code_replaces_the_previous_one(): void
    {
        $first = $this->issue(AuthCodes::PASSWORD_RESET);
        $second = $this->issue(AuthCodes::PASSWORD_RESET);

        $this->assertSame(1, $this->codes()->where('purpose', AuthCodes::PASSWORD_RESET)->count());

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $first,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(422);

        $this->post('/v1/security/reset-password', [
            'email' => $this->user->email,
            'code' => $second,
            'new_password' => 'a-brand-new-password',
        ])->assertStatus(200);
    }

    // ---- helpers ---------------------------------------------------------

    private function issue(string $purpose): string
    {
        return app(AuthCodes::class)->issue((int) $this->user->id, $purpose);
    }

    private function codes()
    {
        return DB::connection('clas_api')->table('auth_codes')->where('user_id', $this->user->id);
    }
}
