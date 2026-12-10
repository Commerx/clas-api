<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * The existing `user` table, carried over from the Yii application.
 *
 * Three things differ from a stock Laravel model and are deliberate:
 * the table is singular, the password column is `password_hash`, and
 * created_at/updated_at are unix integers rather than datetimes — so
 * Eloquent's timestamp handling is switched off.
 */
class User extends Model
{
    protected $table = 'user';

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['password_hash', 'auth_key'];

    protected $casts = [
        'id' => 'integer',
        'allow_guest' => 'integer',
        'guest_expiry_at' => 'integer',
        'is_rid_user' => 'integer',
        'confirmed_at' => 'integer',
        'blocked_at' => 'integer',
        'created_at' => 'integer',
        'updated_at' => 'integer',
        'flags' => 'integer',
    ];

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class, 'user_id', 'id');
    }

    public function lands(): HasMany
    {
        return $this->hasMany(Land::class, 'owner', 'id');
    }

    /**
     * Mirrors dektrium's findUserByUsernameOrEmail: the mobile apps send one
     * `login` field and the user may type either.
     */
    public static function findByLogin(string $login): ?self
    {
        return static::where('username', $login)
            ->orWhere('email', $login)
            ->first();
    }

    /**
     * bcrypt, cost 10, written by Yii's security component. Verified
     * interoperable with PHP 8.5's password_verify, so existing hashes
     * authenticate unchanged and no password reset is required.
     */
    public function validatePassword(string $password): bool
    {
        return password_verify($password, (string) $this->password_hash);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /**
     * Only a positive timestamp means blocked.
     *
     * Deliberately not a null check. The old application compares loosely
     * (`$this->blocked_at != null` in dektrium's User model), so a stored 0
     * reads as *not* blocked there, and its block()/unblock() only ever write
     * `time()` or null. Production carries rows sitting at 0 — ordinary
     * working accounts — and a null check here would refuse them with a 403
     * for no reason a caller could see, on accounts that sign in fine on the
     * old app. Matching the loose comparison is what keeps the two
     * applications agreeing while they run side by side.
     */
    public function isBlocked(): bool
    {
        return (int) $this->blocked_at > 0;
    }

    /**
     * Whether this account is inside the grace period a new signup gets
     * before it has to confirm its email. Login skips both the confirmation
     * and the blocked check while it is.
     *
     * Whether the grace period ever ends here is `clas.enforce_guest_expiry`
     * — see the note on it, which is the whole of why this is not simply a
     * comparison. With it off, this reads `allow_guest` alone, as it always
     * has, and the Yii payments job remains the only thing that closes the
     * window.
     *
     * A missing or zero `guest_expiry_at` counts as no grace period rather
     * than an endless one. Every path that sets `allow_guest` to 1 writes an
     * expiry in the same breath — this application's Registration, the Yii
     * RegistrationController, and the v4 to v7 API controllers — so a row
     * holding one without the other is malformed, and the safe reading of a
     * malformed grace period is that there isn't one. Note that such a row
     * is also invisible to the Yii job, whose `guest_expiry_at <= $ts` is
     * never true for a NULL: today those accounts are in guest mode
     * permanently, and this is what ends that.
     */
    public function allowsGuest(): bool
    {
        if ((int) $this->allow_guest !== 1) {
            return false;
        }

        if (! config('clas.enforce_guest_expiry')) {
            return true;
        }

        return (int) $this->guest_expiry_at > time();
    }

    /**
     * Listing access subscription. Unlike the three below, the old API does not filter
     * this one on expiration_date — only on status — so neither do we.
     */
    public function lastListingSubscription(): ?object
    {
        return DB::table('user_subscription')
            ->where('user_id', $this->id)
            ->where('status', 'Active')
            ->orderByDesc('subscription_id')
            ->first();
    }

    public function wmuSubscription(): ?object
    {
        return $this->activeSubscriptionFrom('wmu_subscription');
    }

    public function darkModeSubscription(): ?object
    {
        // note: table is darkmode_subscription, not dark_mode_subscription,
        // while the response key below uses dark_mode_subscription
        return $this->activeSubscriptionFrom('darkmode_subscription');
    }

    public function fishingLandsSubscription(): ?object
    {
        return $this->activeSubscriptionFrom('fishing_lands_subscription');
    }

    private function activeSubscriptionFrom(string $table): ?object
    {
        return DB::table($table)
            ->where('user_id', $this->id)
            ->where('status', 'Active')
            ->whereRaw('expiration_date >= CURDATE()')
            ->orderByDesc('id')
            ->first();
    }
}
