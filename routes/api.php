<?php

use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\FishingLandsController;
use App\Http\Controllers\Api\V1\HuntersTagsController;
use App\Http\Controllers\Api\V1\ListingsController;
use App\Http\Controllers\Api\V1\ManageListingsController;
use App\Http\Controllers\Api\V1\NotificationsController;
use App\Http\Controllers\Api\V1\ProductSubscriptionController;
use App\Http\Controllers\Api\V1\RequestsController;
use App\Http\Controllers\Api\V1\SecurityController;
use App\Http\Controllers\Api\V1\StripeWebhookController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserSettingsController;
use App\Http\Controllers\Api\V1\WmuController;
use Illuminate\Support\Facades\Route;

/*
 * The rebuilt API.
 *
 * This runs on its own subdomain and is consumed by a new app build; the old
 * domain keeps serving the old Yii application unchanged for builds already
 * in the field. So these endpoints are free to be consistent rather than
 * bug-compatible — see App\Support\V1\ListingRow and App\Http\ApiResponse for
 * what changed and why.
 *
 * The version restarts at v1: this is a different API from the old /api/v7,
 * not a successor to it, and sharing that number would make a logged
 * response impossible to attribute. There is no /api segment either, since
 * the subdomain already says so. Methods are now meaningful: a GET
 * endpoint is a GET.
 */
Route::prefix('v1')->group(function () {
    /*
     * Open endpoints.
     *
     * Everything here is reachable without a token, so each one is listed
     * deliberately and the hygiene test in tests/Feature/ResponseHygieneTest
     * holds this list as the complete set — adding a route outside the
     * guarded group below fails that test until it is named there too.
     *
     * The three that send email are rate limited per IP. The old API had no
     * limit on any of them, and two would send a message to any address
     * given, which makes them a way to have mail from this domain delivered
     * to someone who did not ask for it.
     */
    Route::post('security/login', [SecurityController::class, 'login']);
    Route::get('security/version-check', [SecurityController::class, 'versionCheck']);

    Route::middleware('throttle:6,1')->group(function () {
        Route::post('security/forgot-password', [SecurityController::class, 'forgotPassword']);
        Route::post('user/signup', [UserController::class, 'signup']);

        // Both signed in and not: see App\Http\Middleware\IdentifyToken.
        Route::post('user/send-confirmation-code', [UserController::class, 'sendConfirmationCode'])
            ->middleware('auth.identify');

        /*
         * The other half of those two, which the old web application used to
         * be. Both take the code from the email and neither can require a
         * token: a password cannot be reset by someone who cannot sign in,
         * and an unconfirmed account is refused at login, so requiring auth
         * here would make confirmation impossible to complete.
         *
         * The throttle is doing real work on these two. A six-digit code
         * allows five wrong guesses before it dies (App\Services\AuthCodes),
         * but nothing stops a caller requesting a fresh code and guessing
         * five more, so the per-IP limit is what bounds the whole game rather
         * than each round of it.
         */
        Route::post('security/reset-password', [SecurityController::class, 'resetPassword']);
        Route::post('user/confirm-email', [UserController::class, 'confirmEmail']);
    });

    /*
     * The marketing site's contact form.
     *
     * Open because the people writing in have no account — that is the whole
     * point of a contact form — and it touches nothing but the outgoing mail.
     *
     * The throttle here is deliberately looser than the six above, and it is
     * not what protects the inbox. The website posts this from its own
     * server, so every genuine message arrives from one address; a tight
     * per-IP limit would be a limit on every visitor at once. This bounds a
     * caller hitting the endpoint directly, and ContactController applies a
     * per-sender-address limit that holds whichever way the request arrived.
     */
    Route::post('contact', ContactController::class)
        ->middleware('throttle:30,1');

    /*
     * Stripe's callbacks.
     *
     * No token, because Stripe cannot present one: the signature in the
     * Stripe-Signature header is the authentication, and the handler refuses
     * everything when no signing secret is configured. Listed in
     * ResponseHygieneTest::PUBLIC_ROUTES, which is what stops a route being
     * unauthenticated by accident.
     *
     * Rate limited generously — Stripe retries, and a burst of events on a
     * busy day is normal — but limited, because the URL is public.
     */
    Route::post('stripe/webhook', StripeWebhookController::class)
        ->middleware('throttle:120,1');

    /*
     * Browsing, for a visitor who has not signed in.
     *
     * The old site has never required an account to look at the map or open
     * a property — its access filter guards only `request` — so these stay
     * reachable without a user token. They are not open to the internet:
     * auth.site is the website's own key, held server-side, and
     * auth.identify recognises a visitor who is signed in so the answer
     * matches what the app would give them.
     *
     * Listed in ResponseHygieneTest::SITE_ROUTES, which is what stops a
     * route being unauthenticated by accident.
     */
    Route::middleware(['auth.site', 'auth.identify', 'throttle:120,1'])->group(function () {
        Route::get('listings/public', [ListingsController::class, 'publicIndex']);
        Route::get('listings/public-detail', [ListingsController::class, 'publicDetail']);
    });

    Route::middleware('auth.token')->group(function () {
        Route::get('notifications/list', [NotificationsController::class, 'index']);
        Route::get('notifications/categories', [NotificationsController::class, 'categories']);
        Route::get('notifications/get-notification', [NotificationsController::class, 'show']);

        /*
         * Broadcasts. Who receives one is decided by the category, in
         * App\Services\NotificationBroadcast.
         *
         * subscriber-notification is owner-or-manager only; the old endpoint
         * let any caller post to any property's subscribers, which a
         * subscriber reads as coming from the property they followed.
         */
        Route::post('notifications/submit', [NotificationsController::class, 'submit']);
        Route::post('notifications/community-awareness', [NotificationsController::class, 'communityAwareness']);
        Route::post('notifications/subscriber-notification', [NotificationsController::class, 'subscriberNotification']);
        Route::post('notifications/hunting-alert', [NotificationsController::class, 'huntingAlert']);

        Route::post('notifications/read', [NotificationsController::class, 'markRead']);
        Route::post('notifications/delete-notification', [NotificationsController::class, 'destroy']);
        Route::post('notifications/report-notification', [NotificationsController::class, 'report']);

        Route::get('listings/all', [ListingsController::class, 'all']);
        Route::get('listings/geofence-listings', [ListingsController::class, 'geofenceListings']);
        Route::get('listings/first-nations-listings', [ListingsController::class, 'firstNationsListings']);
        Route::get('listings/search', [ListingsController::class, 'search']);
        Route::get('listings/detail', [ListingsController::class, 'detail']);
        Route::get('listings/availability', [ListingsController::class, 'availability']);
        Route::get('listings/get-blocked-days', [ListingsController::class, 'blockedDays']);
        Route::get('listings/sun-details', [ListingsController::class, 'sunDetails']);

        Route::get('requests/unread-counts', [RequestsController::class, 'unreadCounts']);
        Route::get('requests/list', [RequestsController::class, 'index']);
        Route::get('requests/mine', [RequestsController::class, 'mine']);
        Route::get('requests/bookings', [RequestsController::class, 'bookings']);
        Route::get('requests/listing-bookings', [RequestsController::class, 'listingBookings']);
        Route::get('requests/detail', [RequestsController::class, 'detail']);
        Route::get('requests/upcoming', [RequestsController::class, 'upcoming']);
        Route::get('requests/today-bookings', [RequestsController::class, 'todayBookings']);

        // Booking lifecycle. Decisions are owner-or-manager; the rest are the
        // requester's own. Rows written match the old application exactly.
        Route::post('requests/submit', [RequestsController::class, 'submit']);
        Route::post('requests/accept', [RequestsController::class, 'accept']);
        Route::post('requests/decline', [RequestsController::class, 'decline']);
        Route::post('requests/cancel', [RequestsController::class, 'cancel']);
        Route::post('requests/checkin', [RequestsController::class, 'checkin']);
        Route::post('requests/checkout', [RequestsController::class, 'checkout']);
        Route::post('requests/read', [RequestsController::class, 'markRead']);
        Route::post('requests/delete-request', [RequestsController::class, 'destroy']);

        /*
         * Writes. These share the clas database with the old application, so
         * the rows they create are identical to the ones it created — only
         * the responses and status codes differ.
         */
        Route::post('listings/subscribe', [ListingsController::class, 'subscribe']);
        Route::post('listings/unsubscribe', [ListingsController::class, 'unsubscribe']);
        Route::post('listings/block-day', [ListingsController::class, 'blockDay']);
        Route::post('listings/unblock-day', [ListingsController::class, 'unblockDay']);
        Route::post('listings/block-multiple-days', [ListingsController::class, 'blockMultipleDays']);

        Route::post('security/logout', [SecurityController::class, 'logout']);

        /*
         * The account.
         *
         * Every one of these acts on the caller the token identifies. The old
         * API's three update actions took the account from a `uid` parameter
         * and never checked the token against it — see
         * App\Http\Controllers\Api\V1\UserController.
         */
        Route::get('user/get', [UserController::class, 'get']);
        Route::post('user/update-address', [UserController::class, 'updateAddress']);
        Route::post('user/update-vehicle-info', [UserController::class, 'updateVehicleInfo']);
        Route::post('user/update-profile', [UserController::class, 'updateProfile']);
        Route::post('user/account', [UserController::class, 'account']);
        Route::post('user/deactivate', [UserController::class, 'deactivate']);
        Route::post('user/report-issue', [UserController::class, 'reportIssue']);

        /*
         * Invitations to manage somebody else's listing, from the invited
         * person's side.
         *
         * These replace the accept and decline links in the invitation mail,
         * which pointed at the old web application. Unlike reset and
         * confirmation they need no code: the invitation names an email
         * address, so being signed in as that address is the proof, and that
         * is exactly what the old page checked before it acted.
         *
         * Answering by id and not by code also fixes a gap rather than just
         * relocating one. The invitation stored a user_id resolved when it
         * was sent, so an invitation to an address with no account yet was
         * stuck forever, even after that person signed up — 4 of the 6
         * pending invitations in production are in that state. These match
         * on the address as well, so signing up is enough to find it.
         */
        Route::get('user/invitations', [UserController::class, 'invitations']);
        Route::post('user/invitations/respond', [UserController::class, 'respondToInvitation']);

        /*
         * Subscriptions. Phase 1 of the Moneris-to-Stripe move: new
         * customers are charged through Stripe while the Yii application
         * keeps charging the existing book through Moneris.
         *
         * subscribe takes a Stripe payment method id created on the device,
         * never a card number — the old endpoint took cc_number, cc_expiry
         * and cc_cvv as POST parameters. apply-promocode only quotes a
         * price; it consumes nothing.
         */
        /*
         * The card on file. Changing it is also the migration: a subscriber
         * still on Moneris moves to Stripe here, because the people who
         * change a card are already in the app doing it deliberately —
         * nobody lapses for not noticing a prompt.
         */
        /*
         * Collecting a card in Stripe's own sheet, which is the only route
         * that can finish a 3-D Secure challenge: on the other one the
         * charge comes back needing authentication and the app has no
         * client secret to present it with, so those cards never pay.
         *
         * Charges nothing and creates nothing. It hands back a SetupIntent;
         * the payment method the sheet produces then goes to subscribe,
         * payment-method or update-payment as before.
         */
        Route::post('user/setup-intent', [UserController::class, 'setupIntent'])
            ->middleware('throttle:10,1');

        Route::get('user/payment-method', [UserController::class, 'paymentMethod']);
        Route::post('user/payment-method', [UserController::class, 'updatePaymentMethod'])
            ->middleware('throttle:10,1');

        Route::post('user/apply-promocode', [UserController::class, 'applyPromocode']);
        Route::post('user/subscribe', [UserController::class, 'subscribe'])
            ->middleware('throttle:10,1');

        /*
         * Cancelling, which neither application has ever offered.
         *
         * A subscriber's only way to stop renewing was to let their card
         * fail. The renewal reminder forced the issue: a mail saying "we
         * will charge your card on the 17th" has to be able to answer
         * "then don't".
         *
         * Cancelling does not revoke access — the subscription runs to the
         * date already paid for — so these are not refunds and nothing here
         * touches money.
         */
        Route::get('user/subscription', [UserController::class, 'subscriptionStatus']);
        Route::post('user/cancel-subscription', [UserController::class, 'cancelSubscription']);
        Route::post('user/resume-subscription', [UserController::class, 'resumeSubscription']);

        /*
         * The three add-on products, bought on their own. A year of each
         * comes free with a property-access subscription, so these are for
         * buying one separately or renewing after that year.
         *
         * Paths kept as the app calls them. One controller for all three;
         * the old API had three of ~350 lines each.
         */
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('wmu-subscription/subscribe', [ProductSubscriptionController::class, 'wmu']);
            Route::post('dark-mode-subscription/subscribe', [ProductSubscriptionController::class, 'darkMode']);
            Route::post('fishing-lands-subscription/subscribe', [ProductSubscriptionController::class, 'fishingLands']);
        });

        Route::get('user-settings/get-notification-settings', [UserSettingsController::class, 'get']);
        Route::post('user-settings/save-notification-settings', [UserSettingsController::class, 'save']);

        /*
         * A hunter's tags, which are what a hunting alert matches on.
         *
         * The old controller's `list` and `categories` actions are not here:
         * both were copies of the Notifications endpoints of the same name
         * and both answer with a PHP fatal error on the live old API. See
         * App\Http\Controllers\Api\V1\HuntersTagsController.
         */
        Route::get('hunters-tags/get-all-tags', [HuntersTagsController::class, 'index']);
        Route::get('hunters-tags/get-tag', [HuntersTagsController::class, 'show']);
        Route::post('hunters-tags/add-tag', [HuntersTagsController::class, 'store']);
        Route::post('hunters-tags/update-tag', [HuntersTagsController::class, 'update']);
        Route::post('hunters-tags/delete-tag', [HuntersTagsController::class, 'destroy']);

        // Saved conversations with the in-app assistant: storage only.
        Route::get('chat/list', [ChatController::class, 'index']);
        Route::get('chat/get-history', [ChatController::class, 'show']);
        Route::post('chat/add-history', [ChatController::class, 'store']);
        Route::post('chat/update-history', [ChatController::class, 'update']);
        Route::post('chat/delete-history', [ChatController::class, 'destroy']);

        /*
         * Reference data. None of it is per-account; the token is required
         * only because the old API required one.
         */
        Route::get('wmu/games', [WmuController::class, 'games']);
        Route::get('wmu/game-season-details', [WmuController::class, 'gameSeasonDetails']);
        Route::get('wmu/species', [WmuController::class, 'species']);

        Route::get('fishing-lands/province-regulations', [FishingLandsController::class, 'index']);
        Route::get('fishing-lands/regulations', [FishingLandsController::class, 'show']);

        /*
         * A listing from its owner's side.
         *
         * Every one of these goes through App\Support\V1\ListingAccess:
         * the old `detail` had no ownership check at all, and the rest
         * counted a manager invitation that had never been accepted.
         * add-manager and delete-manager are owner-only, because in the old
         * API a manager could appoint and remove other managers.
         *
         * The signage order and payment endpoints — promocode, add-signages,
         * update-shipping-cost, update-payment — are group 7.
         */
        Route::get('manage-listings/all', [ManageListingsController::class, 'index']);
        Route::get('manage-listings/detail', [ManageListingsController::class, 'show']);
        Route::get('manage-listings/availability', [ManageListingsController::class, 'availability']);

        Route::post('manage-listings/add', [ManageListingsController::class, 'store']);
        Route::post('manage-listings/update-description', [ManageListingsController::class, 'updateDescription']);
        Route::post('manage-listings/update-location', [ManageListingsController::class, 'updateLocation']);
        Route::post('manage-listings/update-features-rules', [ManageListingsController::class, 'updateFeaturesRules']);
        Route::post('manage-listings/update-clas-controls', [ManageListingsController::class, 'updateClasControls']);
        Route::post('manage-listings/update-signage', [ManageListingsController::class, 'updateSignage']);
        Route::post('manage-listings/delete-signage', [ManageListingsController::class, 'deleteSignage']);
        Route::post('manage-listings/update-shipping-info', [ManageListingsController::class, 'updateShippingInfo']);

        /*
         * The signage order and its payment.
         *
         * update-shipping-cost takes the *method*, not its price: the old
         * endpoint read the amount out of a string the caller supplied, and
         * that amount was what update-payment charged. update-payment takes
         * a Stripe payment method id created on the device, never a card
         * number.
         */
        Route::post('manage-listings/add-signages', [ManageListingsController::class, 'addSignages']);
        Route::post('manage-listings/promocode', [ManageListingsController::class, 'promocode']);
        Route::post('manage-listings/update-shipping-cost', [ManageListingsController::class, 'updateShippingCost']);
        Route::post('manage-listings/update-payment', [ManageListingsController::class, 'updatePayment'])
            ->middleware('throttle:10,1');

        Route::post('manage-listings/publish', [ManageListingsController::class, 'publish']);
        Route::post('manage-listings/unpublish', [ManageListingsController::class, 'unpublish']);
        Route::post('manage-listings/delete-land', [ManageListingsController::class, 'destroy']);

        Route::post('manage-listings/upload-photos', [ManageListingsController::class, 'uploadPhoto']);
        Route::post('manage-listings/delete-photos', [ManageListingsController::class, 'deletePhoto']);

        // Inviting somebody sends them mail, so it is rate limited per IP.
        Route::middleware('throttle:12,1')->group(function () {
            Route::post('manage-listings/add-manager', [ManageListingsController::class, 'addManager']);
        });
        Route::post('manage-listings/delete-manager', [ManageListingsController::class, 'deleteManager']);
    });
});
