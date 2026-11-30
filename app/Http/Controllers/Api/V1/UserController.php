<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Mail\IssueReported;
use App\Models\Profile;
use App\Models\User;
use App\Services\AuthCodes;
use App\Services\CardOnFile;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Registration;
use App\Services\SubscriptionCancellation;
use App\Services\SubscriptionPurchase;
use App\Support\V1\AccountPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Rebuild of modules/api/controllers/v7/UserController.php.
 *
 * Registration, the account the app shows on its profile screen, and the
 * writes to it.
 *
 * The three update actions are the reason this group was worth rebuilding
 * carefully. In the old API each of them read like this:
 *
 *     $user = User::findOne(['auth_key' => $auth_key, 'id' => $uid]);
 *     $profile = Profile::findOne(['user_id' => $uid]);
 *     $profile->load($postedData);
 *     $profile->save();
 *
 * `$user` is assigned and never read. The controller has no access filter, so
 * nothing else checks the token either: the profile that gets written is
 * whichever one `uid` names, and the token is never required to match it or
 * to be valid at all. Here every write goes to the caller resolved from the
 * token by the auth.token middleware, `uid` is a cross-check and never a
 * lookup, and the columns a request may touch are listed rather than taken
 * from whatever was posted.
 *
 * user/subscribe and user/apply-promocode are not here: both run card
 * payments through Moneris and belong with the rest of payments, after the
 * Stripe decision.
 */
class UserController extends Controller
{
    /**
     * The reply to every send-confirmation-code call that is not a signed-in
     * caller asking about their own confirmed account.
     */
    private const SENT_MESSAGE = 'If that account needs confirming, a code is on its way. '
        .'Enter it in the app to complete registration.';

    /**
     * One message for a wrong code, an expired code, and an address with no
     * account — so this endpoint cannot be used to discover which addresses
     * are registered. Matches SecurityController's wording for the same
     * reason.
     */
    private const BAD_CODE = 'That code is not valid or has expired. Please request a new one.';

    /** Columns update-address may write. */
    private const ADDRESS_FIELDS = [
        'first_name', 'last_name', 'street', 'city', 'province', 'country',
        'postal_code', 'phone',
    ];

    /** Columns update-vehicle-info may write. */
    private const VEHICLE_FIELDS = [
        'vehicle_description', 'vehicle_year', 'vehicle_make', 'vehicle_model',
        'vehilcle_color', 'license_plate', 'driver_license_number',
        'other_features',
    ];

    /** Columns update-profile may write: both of the above, plus the bio. */
    private const PROFILE_FIELDS = [
        'display_name', 'brief_bio', 'occupation', 'guide_number',
    ];

    public function signup(Request $request, Registration $registration): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            // dektrium's rules, kept so the two applications accept the same
            // usernames: a letter, then word characters.
            'username' => [
                'required', 'string', 'min:3', 'max:20',
                'regex:/^[a-zA-Z]\w+$/', 'unique:user,username',
            ],
            'email' => ['required', 'email', 'max:255', 'unique:user,email'],
            'password' => ['required', 'string', 'min:6'],
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'terms_of_use' => ['required', 'accepted'],
            'guide_number' => ['nullable', 'string', 'max:50'],
            'display_name' => ['nullable', 'string', 'max:100'],
            'vehicle_description' => ['nullable', 'string'],
        ], [
            'terms_of_use.accepted' => 'You must agree to the Terms of Use before sign up.',
            'username.regex' => 'A username must start with a letter and contain only letters, numbers and underscores.',
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        [$user, $mailed] = $registration->register($validator->validated());

        return ApiResponse::data(
            AccountPayload::identity($user) + ['confirmation_sent' => $mailed],
            201,
        );
    }

    /** The caller's own account and profile. */
    public function get(Request $request): JsonResponse
    {
        return ApiResponse::data(AccountPayload::withProfile($this->caller($request)));
    }

    public function updateAddress(Request $request): JsonResponse
    {
        return $this->writeProfile($request, self::ADDRESS_FIELDS, [
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'street' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:60'],
            'province' => ['required', 'string', 'max:60'],
            'country' => ['required', 'string', 'max:30'],
            'postal_code' => ['required', 'string', 'max:30'],
            'phone' => ['required', 'string', 'min:10', 'max:15'],
        ]);
    }

    public function updateVehicleInfo(Request $request): JsonResponse
    {
        return $this->writeProfile($request, self::VEHICLE_FIELDS, [
            'driver_license_number' => ['required', 'string', 'max:60'],
        ] + $this->vehicleRules());
    }

    public function updateProfile(Request $request): JsonResponse
    {
        return $this->writeProfile(
            $request,
            array_merge(self::ADDRESS_FIELDS, self::VEHICLE_FIELDS, self::PROFILE_FIELDS),
            [
                'first_name' => ['required', 'string', 'max:60'],
                'last_name' => ['required', 'string', 'max:60'],
                'street' => ['required', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:60'],
                'province' => ['required', 'string', 'max:60'],
                'country' => ['required', 'string', 'max:30'],
                'postal_code' => ['required', 'string', 'max:30'],
                'phone' => ['required', 'string', 'min:10', 'max:15'],
                'driver_license_number' => ['required', 'string', 'max:60'],
                'display_name' => ['nullable', 'string', 'max:100'],
                'brief_bio' => ['nullable', 'string'],
                'occupation' => ['nullable', 'string', 'max:255'],
                'guide_number' => ['nullable', 'string', 'max:50'],
            ] + $this->vehicleRules(),
        );
    }

    /**
     * Change the password.
     *
     * This rotates `auth_key`, which the old endpoint did not: a password
     * changed because it might have leaked left every token issued under the
     * old one working indefinitely. Rotating signs the account out everywhere,
     * which is the expected result of changing a password, so the new token is
     * returned here for the caller to keep using.
     */
    public function account(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:6'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $user = $this->caller($request);

        if (! $user->validatePassword((string) $request->input('current_password'))) {
            return ApiResponse::invalid([
                'current_password' => ['That is not your current password.'],
            ]);
        }

        $user->password_hash = Hash::make((string) $request->input('new_password'));
        $user->auth_key = Str::random(32);
        $user->updated_at = time();
        $user->save();

        return ApiResponse::data([
            'token' => $user->auth_key,
            'message' => 'Your password has been changed. Other devices will need to sign in again.',
        ]);
    }

    /**
     * Close the account.
     *
     * Blocks it and rotates the token, so every signed-in device stops
     * working immediately. Nothing is deleted: the user's requests and
     * listings are referenced by other people's records.
     */
    public function deactivate(Request $request): JsonResponse
    {
        $user = $this->caller($request);

        // Carried over: a user part-way through a six-month subscription
        // cannot close the account themselves. subscription_type 2 was the
        // six-month plan; it is no longer sold but existing rows remain.
        $subscription = $user->lastListingSubscription();

        if ($subscription !== null && (int) $subscription->subscription_type === 2) {
            return ApiResponse::error(
                "You can't deactivate your account since you are subscribed for 6 months access!",
                409,
            );
        }

        $user->blocked_at = time();
        $user->auth_key = Str::random(32);
        $user->updated_at = time();
        $user->save();

        return ApiResponse::data(['deactivated' => true]);
    }

    /** Send the user's report to the admin address. */
    public function reportIssue(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'subject' => ['required', 'string', 'max:255'],
            'issue_type' => ['required', 'string', 'max:100'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $user = $this->caller($request);

        $mail = Mail::to(config('clas.admin_email'));

        if ($copies = config('clas.issue_notify_emails')) {
            $mail->bcc($copies);
        }

        $mail->send(new IssueReported(
            reporterName: (string) ($user->profile?->name ?: $user->username),
            reporterEmail: (string) $user->email,
            issueSubject: (string) $request->input('subject'),
            issueType: (string) $request->input('issue_type'),
            body: (string) $request->input('message'),
        ));

        return ApiResponse::data(['reported' => true]);
    }

    /**
     * Resend the email confirmation link.
     *
     * Two callers, and they get different treatment on purpose. A signed-in
     * caller is asking about their own account, so the answer can be specific.
     * A caller supplying only an email address is unauthenticated — the app
     * needs this on the sign-in screen — and gets the same reply whatever the
     * address turns out to be. The old endpoint answered "User does not
     * exists!", "This account has already been confirmed!" or success, which
     * between them reported whether any given address had an account and
     * whether it was active. It was also a GET, so those answers were
     * reachable by following a link.
     */
    public function sendConfirmationCode(Request $request, Registration $registration): JsonResponse
    {
        $caller = $request->attributes->get('api_user');

        if ($caller instanceof User) {
            if ($caller->isConfirmed()) {
                return ApiResponse::error('This account has already been confirmed.', 409);
            }

            $registration->sendConfirmation($caller);

            return ApiResponse::data(['message' => self::SENT_MESSAGE]);
        }

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $user = User::where('email', trim((string) $request->input('email')))->first();

        if ($user !== null && ! $user->isConfirmed() && ! $user->isBlocked()) {
            $registration->sendConfirmation($user);
        }

        return ApiResponse::data(['message' => self::SENT_MESSAGE]);
    }

    /**
     * Confirm an email address with the code from the message.
     *
     * The other half of send-confirmation-code, and what the Yii
     * application's /user/registration/confirm page used to do. It is the
     * most important of the flows moved off that application: login refuses
     * an unconfirmed account once its guest period runs out, so without this
     * a new signup eventually becomes an account nobody can enter.
     *
     * Unauthenticated, for that same reason — requiring a token would mean
     * requiring the thing confirmation unlocks.
     *
     * Confirming an already-confirmed account answers success rather than an
     * error. The caller asked for a state that is already true, and someone
     * who taps the button twice should not be told off for it.
     */
    public function confirmEmail(Request $request, AuthCodes $codes): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'max:16'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $user = User::where('email', trim((string) $request->input('email')))->first();

        // An unknown address and a wrong code answer identically, so this
        // cannot be used to find out which addresses have accounts.
        if ($user === null || $user->isBlocked()) {
            return ApiResponse::error(self::BAD_CODE, 422);
        }

        if ($user->isConfirmed()) {
            return ApiResponse::data(['message' => 'This account is already confirmed.']);
        }

        $result = $codes->verify(
            (int) $user->id,
            AuthCodes::EMAIL_CONFIRMATION,
            trim((string) $request->input('code')),
        );

        if ($result === AuthCodes::LOCKED) {
            return ApiResponse::error(
                'That code has had too many wrong attempts. Please request a new one.',
                429
            );
        }

        if ($result !== AuthCodes::OK) {
            return ApiResponse::error(self::BAD_CODE, 422);
        }

        // Unix seconds, because the Yii application reads this column too.
        $user->confirmed_at = time();
        $user->updated_at = time();
        $user->save();

        return ApiResponse::data(['message' => 'Your email address has been confirmed.']);
    }

    /**
     * Invitations waiting for the caller to accept or decline.
     *
     * Matched on the account id *or* the invited address. Both, because
     * `land_managers.user_id` is resolved when the invitation is sent: an
     * invitation to somebody without an account stored 0, and matching on the
     * id alone would hide it from them forever even after they signed up.
     * Legacy rows hold 0 rather than NULL, so neither a null check nor an id
     * match finds them — the address is the only thing that does.
     */
    public function invitations(Request $request): JsonResponse
    {
        return ApiResponse::data(['invitations' => $this->pendingInvitations($this->caller($request))]);
    }

    /**
     * Accept or decline one.
     *
     * Replaces the accept and decline links in the invitation mail, which
     * went to a page on the old web application. That page required the
     * invited person to be signed in as the account named, and so does this:
     * being that person is the whole authorisation, which is why no emailed
     * code is involved.
     */
    public function respondToInvitation(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id' => ['required', 'integer'],
            'status' => ['required', 'string', 'in:accepted,declined'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $caller = $this->caller($request);
        $status = (string) $request->input('status');

        $invitation = DB::table('land_managers')
            ->where('id', (int) $request->input('id'))
            ->first(['id', 'user_id', 'user_email', 'status']);

        /*
         * Somebody else's invitation is reported as missing, not forbidden.
         * These ids are sequential, so a "that is not yours" would let a
         * caller count invitations and learn that a given id exists.
         */
        if ($invitation === null || ! $this->invitationBelongsTo($invitation, $caller)) {
            return ApiResponse::notFound('No such invitation.');
        }

        if ($invitation->status !== 'pending') {
            return ApiResponse::error('That invitation has already been answered.', 409);
        }

        DB::table('land_managers')
            ->where('id', (int) $invitation->id)
            ->update([
                'status' => $status,
                /*
                 * Claim the row while we are here. It may have been sent
                 * before this account existed, in which case user_id is 0 and
                 * every other part of the system — this API and the Yii
                 * application both — looks the manager up by id.
                 */
                'user_id' => (int) $caller->id,
                'updated_at' => now(),
            ]);

        return ApiResponse::data([
            'status' => $status,
            'invitations' => $this->pendingInvitations($caller),
        ]);
    }

    /** Whether this invitation is the caller's to answer. */
    private function invitationBelongsTo(object $invitation, User $caller): bool
    {
        if ((int) $invitation->user_id === (int) $caller->id) {
            return true;
        }

        // Addresses are compared case-insensitively: the invitation carries
        // whatever the owner typed, which is not always how the invited
        // person registered.
        return strcasecmp(
            trim((string) $invitation->user_email),
            trim((string) $caller->email),
        ) === 0;
    }

    /** @return array<int, array<string, mixed>> */
    private function pendingInvitations(User $caller): array
    {
        return DB::table('land_managers as m')
            ->join('land as l', 'l.land_id', '=', 'm.land_id')
            ->leftJoin('profile as p', 'p.user_id', '=', 'l.owner')
            ->where('m.status', 'pending')
            ->where(function ($mine) use ($caller) {
                $mine->where('m.user_id', (int) $caller->id)
                    ->orWhereRaw('LOWER(TRIM(m.user_email)) = ?', [
                        mb_strtolower(trim((string) $caller->email)),
                    ]);
            })
            ->orderBy('m.id')
            ->get([
                'm.id', 'm.land_id', 'm.first_name', 'm.last_name',
                'l.land_name', 'p.name as owner_name', 'm.created',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'land_id' => (int) $row->land_id,
                'listing_name' => (string) $row->land_name,
                'owner_name' => (string) ($row->owner_name ?? ''),
                'invited_as' => trim($row->first_name.' '.$row->last_name),
                'invited_on' => (string) $row->created,
            ])
            ->all();
    }

    /**
     * Apply a write to the caller's own profile.
     *
     * `$fields` is what this endpoint is allowed to change; anything else in
     * the request is ignored rather than rejected, because the apps post the
     * whole profile screen at once. A missing profile row is created, since
     * several endpoints assume one exists and a few old accounts have none.
     */
    private function writeProfile(Request $request, array $fields, array $rules): JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $userId = $this->userId($request);
        $profile = Profile::firstOrNew(['user_id' => $userId]);

        foreach ($fields as $field) {
            if ($request->has($field)) {
                $profile->{$field} = $request->input($field);
            }
        }

        $first = trim((string) $profile->first_name);
        $last = trim((string) $profile->last_name);
        $full = trim($first.' '.$last);

        if ($full !== '') {
            $profile->name = $full;
        }

        // A recorded guide number is what makes someone a guide, as before.
        // Recomputed from the stored value rather than the request, so an
        // endpoint that cannot write the number cannot change the flag.
        $profile->guide = ! empty($profile->guide_number) ? 'Yes' : 'No';

        $profile->save();

        return ApiResponse::data(AccountPayload::withProfile($this->caller($request)->fresh()));
    }

    /**
     * What a subscription costs, with a promo code applied.
     *
     * A read: no code is consumed and nothing is charged, so the app can
     * show a total before the customer commits. The old endpoint behaved the
     * same way, but its discount calculation gave 100% off for any code
     * present in `promo_codes` regardless of the code's type — see
     * App\Services\Payments\Promocodes.
     */
    public function applyPromocode(Request $request, SubscriptionPurchase $purchase): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'promo_code' => ['required', 'string', 'max:32'],
            'subscription_type' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $type = (int) $request->input('subscription_type');

        if (! array_key_exists($type, (array) config('clas.subscriptions.types'))) {
            return ApiResponse::invalid([
                'subscription_type' => ['That subscription type does not exist.'],
            ]);
        }

        $discount = $purchase->quote($type, (string) $request->input('promo_code'));

        if (! $discount->wasApplied()) {
            return ApiResponse::error('That promo code is not valid.', 422);
        }

        return ApiResponse::data($discount->toArray());
    }

    /**
     * Buy a property-access subscription.
     *
     * Takes a Stripe payment method id created on the device, never a card
     * number — the old endpoint took `cc_number`, `cc_expiry` and `cc_cvv` as
     * POST parameters, which is what puts that application in PCI DSS SAQ D
     * scope. `payment_method_id` is only required when there is something to
     * pay: a code worth 100% needs no card.
     *
     * The subscription is written with `auto_renew = 0` and
     * `gateway = 'stripe'`, which is what keeps the old Yii renewal cron off
     * it; docs/moneris-to-stripe-migration.md explains why that matters.
     */
    public function subscribe(Request $request, SubscriptionPurchase $purchase): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'subscription_type' => ['required', 'integer'],
            'payment_method_id' => ['nullable', 'string', 'max:255'],
            'promo_code' => ['nullable', 'string', 'max:32'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        if (! app(PaymentGateway::class)->isConfigured()) {
            // No usable key, or a key this deployment refuses — see
            // config/services.php. Saying so beats a gateway error.
            return ApiResponse::error('Payments are not available on this server.', 503);
        }

        $type = (int) $request->input('subscription_type');

        if (! array_key_exists($type, (array) config('clas.subscriptions.types'))) {
            return ApiResponse::invalid([
                'subscription_type' => ['That subscription type does not exist.'],
            ]);
        }

        if (! config('clas.subscriptions.types.'.$type.'.sold')) {
            return ApiResponse::error('That subscription is no longer offered.', 409);
        }

        try {
            $result = $purchase->buy(
                user: $this->caller($request),
                type: $type,
                code: (string) $request->input('promo_code', ''),
                paymentMethodId: (string) $request->input('payment_method_id', ''),
            );
        } catch (PaymentGatewayException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::data([
            'subscription_id' => $result['subscription_id'],
            'amount_paid' => $result['discount']->total,
            'discount' => $result['discount']->wasApplied()
                ? $result['discount']->toArray()
                : null,
            'reference' => $result['payment']?->reference,
            'account' => AccountPayload::withProfile($this->caller($request)->fresh()),
        ], 201);
    }

    /**
     * What the caller's subscription is doing.
     *
     * Reports `renews` separately from `cancelled`, because they are not
     * opposites: a legacy plan type, or a row the old cron does not select,
     * will simply run out without anybody having cancelled it. The app needs
     * to know whether to say "renews on" or "access ends on".
     */
    public function subscriptionStatus(Request $request, SubscriptionCancellation $subscriptions): JsonResponse
    {
        $status = $subscriptions->status($this->caller($request));

        return ApiResponse::data($status ?? ['subscription_id' => null, 'renews' => false]);
    }

    /**
     * Stop a subscription renewing.
     *
     * The first time either application has offered this. Access is not
     * revoked — the subscription runs to the date already paid for — so this
     * is a change to what happens next, not a refund.
     *
     * What it writes depends on which processor owns the row:
     * App\Services\SubscriptionCancellation explains why resuming is not the
     * mirror image of cancelling.
     */
    public function cancelSubscription(Request $request, SubscriptionCancellation $subscriptions): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        try {
            $subscriptions->cancel(
                $this->caller($request),
                (string) $request->input('reason', ''),
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::data(
            $subscriptions->status($this->caller($request)) ?? ['subscription_id' => null],
        );
    }

    /** Put a cancelled subscription back on renewal, while it is still running. */
    public function resumeSubscription(Request $request, SubscriptionCancellation $subscriptions): JsonResponse
    {
        try {
            $subscriptions->resume($this->caller($request));
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::data(
            $subscriptions->status($this->caller($request)) ?? ['subscription_id' => null],
        );
    }

    /**
     * Start collecting a card in Stripe's own sheet.
     *
     * The app can build its own card form and send the resulting
     * payment_method_id to subscribe or payment-method, and that still
     * works. What it cannot do on that route is finish a 3-D Secure
     * challenge: the charge comes back requiring one, the app has no
     * client secret to present it with, and the cardholder is simply told
     * the payment did not complete. Those cards can never pay.
     *
     * This hands the app a SetupIntent instead, so authentication happens in
     * the sheet before any money is involved, and the charge that follows is
     * against a card the issuer has already approved. It is also the route
     * Stripe is pushing everyone towards — the card widgets the other flow
     * depends on are being retired.
     *
     * Nothing is charged here, and no subscription or order is created. The
     * app takes the payment method the sheet produces and calls subscribe,
     * payment-method or update-payment with it exactly as before.
     */
    public function setupIntent(Request $request, PaymentGateway $gateway): JsonResponse
    {
        if (! $gateway->isConfigured()) {
            return ApiResponse::error('Payments are not available on this server.', 503);
        }

        $validator = Validator::make($request->all(), [
            // The API version the caller's SDK speaks. Optional: without it
            // the sheet cannot list cards already on file, which is a
            // smaller loss than guessing a version Stripe would refuse.
            'stripe_version' => ['nullable', 'string', 'max:32'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        $version = trim((string) $request->input('stripe_version', ''));

        try {
            $session = $gateway->beginCardSetup(
                $this->caller($request),
                $version === '' ? null : $version,
            );
        } catch (PaymentGatewayException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::data([
            'setup_intent_id' => $session->setupIntentId,
            'client_secret' => $session->clientSecret,
            'customer_id' => $session->customerId,

            // Returned rather than built into the app, so the key can be
            // rotated or the account changed without a release.
            'publishable_key' => $session->publishableKey,
            'ephemeral_key' => $session->ephemeralKey,
            'merchant_display_name' => 'Canadian Land Access',
        ]);
    }

    /**
     * Which processor holds the card.
     *
     * For support and reporting rather than for display: the migration is
     * silent by decision, because nothing changes from the customer's side
     * and the statement descriptor is the same on both processors.
     */
    public function paymentMethod(Request $request, CardOnFile $cards): JsonResponse
    {
        $current = $cards->current($this->caller($request));

        return ApiResponse::data($current ?? ['gateway' => null, 'has_card' => false]);
    }

    /**
     * Replace the card on file.
     *
     * Takes a Stripe payment method id created on the device, never a card
     * number. For a subscriber still on Moneris this is also the migration:
     * the subscription moves to Stripe in the same statement that hides it
     * from the old Yii cron, and the Moneris token is left intact so the row
     * can be handed back.
     *
     * Changing a card is a better migration trigger than a renewal, because
     * the people it moves are already in the app deliberately touching their
     * payment details — nobody lapses for not noticing a prompt.
     * App\Services\CardOnFile has the detail.
     */
    public function updatePaymentMethod(Request $request, CardOnFile $cards): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'payment_method_id' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::invalid($validator->errors()->toArray());
        }

        if (! app(PaymentGateway::class)->isConfigured()) {
            return ApiResponse::error('Payments are not available on this server.', 503);
        }

        try {
            $result = $cards->replace(
                $this->caller($request),
                (string) $request->input('payment_method_id'),
            );
        } catch (PaymentGatewayException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::data([
            'card' => [
                'brand' => $result['card']->brand,
                'last4' => $result['card']->last4,
                'expiry' => $result['card']->expiry(),
            ],
            /*
             * True when this call moved the account off Moneris.
             *
             * Not for the customer — the move is silent by decision. It is
             * here so the app can report it and so the rate at which the
             * book drains is measurable, which is the only measure of it.
             */
            'moved_to_stripe' => $result['moved'],
            'subscriptions_updated' => $result['subscriptions'],
        ]);
    }

    /** @return array<string,list<string>> */
    private function vehicleRules(): array
    {
        return [
            'vehicle_description' => ['nullable', 'string'],
            'vehicle_year' => ['nullable', 'string', 'max:30'],
            'vehicle_make' => ['nullable', 'string', 'max:60'],
            'vehicle_model' => ['nullable', 'string', 'max:60'],
            'vehilcle_color' => ['nullable', 'string', 'max:60'],
            'license_plate' => ['nullable', 'string', 'max:60'],
            'other_features' => ['nullable', 'string', 'max:255'],
        ];
    }
}
