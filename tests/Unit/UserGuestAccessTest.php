<?php

namespace Tests\Unit;

use App\Models\User;
use Tests\TestCase;

/**
 * The grace period a new account gets before it must confirm its email.
 *
 * Login skips both the confirmation check and the blocked check while
 * `allowsGuest()` is true, so this predicate is the whole of what stands
 * between an unconfirmed account and the API.
 *
 * Until `clas.enforce_guest_expiry` is switched on it reads `allow_guest`
 * alone, exactly as it always has, and the Yii application's nightly
 * payments job is the only thing that ever closes the window. These tests
 * pin both halves: that the default is unchanged, and that the flag does
 * what it claims when someone turns it on.
 *
 * No database — the question is entirely about how two columns and one
 * setting are read.
 */
class UserGuestAccessTest extends TestCase
{
    private function userWith(mixed $allowGuest, mixed $expiry): User
    {
        return (new User)->forceFill([
            'allow_guest' => $allowGuest,
            'guest_expiry_at' => $expiry,
        ]);
    }

    private function enforce(bool $on): void
    {
        config(['clas.enforce_guest_expiry' => $on]);
    }

    /**
     * What a deployment that sets nothing gets. Skipped rather than failed
     * when the environment is deliberately forcing the flag, because then
     * there is no default being exercised to test.
     */
    public function test_the_flag_is_off_by_default(): void
    {
        if (getenv('CLAS_ENFORCE_GUEST_EXPIRY') !== false) {
            $this->markTestSkipped('CLAS_ENFORCE_GUEST_EXPIRY is set in this environment, so the committed default is not what is being read.');
        }

        $this->assertFalse(
            (bool) config('clas.enforce_guest_expiry'),
            'Switching this on changes login for the mobile app too, so it is a decision rather than a default.'
        );
    }

    /* Without the flag: allow_guest alone decides, expiry or no expiry. */

    public function test_without_enforcement_an_expired_grace_period_still_allows_guest(): void
    {
        $this->enforce(false);

        $this->assertTrue(
            $this->userWith(1, time() - 86400)->allowsGuest(),
            'This is the behaviour the Yii payments job exists to clean up; it must not change until the flag is on.'
        );
    }

    public function test_without_enforcement_a_live_grace_period_allows_guest(): void
    {
        $this->enforce(false);

        $this->assertTrue($this->userWith(1, time() + 86400)->allowsGuest());
    }

    /* With the flag: the expiry is honoured here rather than in the old app. */

    public function test_with_enforcement_a_live_grace_period_allows_guest(): void
    {
        $this->enforce(true);

        $this->assertTrue($this->userWith(1, time() + 86400)->allowsGuest());
    }

    public function test_with_enforcement_an_expired_grace_period_does_not(): void
    {
        $this->enforce(true);

        $this->assertFalse(
            $this->userWith(1, time() - 1)->allowsGuest(),
            'The point of the flag: an unconfirmed account stops logging in once its seven days are up, whether or not the Yii job ran.'
        );
    }

    /**
     * A row with a grace period flag and no expiry is malformed — every path
     * that sets one sets the other. It is also invisible to the Yii job,
     * whose `guest_expiry_at <= $ts` is never true for a NULL, so today such
     * an account is in guest mode permanently.
     */
    public function test_with_enforcement_a_missing_expiry_is_no_grace_period(): void
    {
        $this->enforce(true);

        $this->assertFalse($this->userWith(1, null)->allowsGuest());
        $this->assertFalse($this->userWith(1, 0)->allowsGuest());
    }

    /* allow_guest still decides first, under either setting. */

    public function test_a_cleared_flag_is_never_guest_access(): void
    {
        foreach ([false, true] as $enforcing) {
            $this->enforce($enforcing);

            $this->assertFalse($this->userWith(0, time() + 86400)->allowsGuest());
            $this->assertFalse($this->userWith(null, time() + 86400)->allowsGuest());
        }
    }

    /**
     * The column is an INT NULL, but a driver may hand back a string, which
     * is what the loose comparison in isBlocked() is about on the next
     * column along.
     */
    public function test_string_values_are_read_as_numbers(): void
    {
        $this->enforce(true);

        $this->assertTrue($this->userWith('1', (string) (time() + 86400))->allowsGuest());
        $this->assertFalse($this->userWith('1', (string) (time() - 86400))->allowsGuest());
    }
}
