<?php

/*
 * Reference data and prices the app downloads on startup.
 *
 * These were literals inside the old SecurityController::actionVersionCheck,
 * which meant a price change was a code deploy. They are configuration here,
 * but they are still the same values — the apps display them, so changing one
 * changes what a user is quoted.
 */

return [
    /*
     * The website's own key, for the pages it serves to signed-out
     * visitors. Server-side only: it never reaches a browser. Unset means
     * the guest browsing endpoints refuse every caller.
     */
    'site_key' => env('CLAS_SITE_KEY', ''),


    /*
     * Where the Yii application still lives.
     *
     * Email confirmation and password reset are web pages served by that
     * application, and the links in the mail this API sends have to point at
     * it. Both applications share one `token` table, so a link created here
     * is consumed there.
     */
    'legacy_web_url' => env('LEGACY_WEB_URL', 'https://canadianlandaccess.com'),

    /*
     * Where the public website lives.
     *
     * Distinct from `legacy_web_url` above, which has to keep pointing at
     * the Yii application for as long as it serves the confirmation and
     * password reset pages. This one is the Next.js site, and it is where
     * the converted boundary files are served from.
     */
    'web_url' => env('WEB_URL', 'https://canadianlandaccess.com'),

    /* Who hears about a reported issue, beyond the admin address. */
    'issue_notify_emails' => array_filter(explode(',', (string) env('ISSUE_NOTIFY_EMAILS', ''))),

    'admin_email' => env('ADMIN_EMAIL', 'info@canadianlandaccess.com'),

    /*
     * Addresses this deployment is allowed to send mail to.
     *
     * Empty means no restriction, which is what production wants. Naming any
     * domain turns the restriction on: a message is cancelled unless **every**
     * recipient is at one of them, and the attempt is logged.
     *
     * The dev host carries a copy of the production database. The scrub
     * rewrites addresses to `@dev.invalid`, but that is one SQL script
     * standing between a staging cron and sixteen thousand real people — and
     * it only protects rows that existed when it ran. A new import, a missed
     * table, a hand-restored row: any of those puts a live address back in
     * reach of a job that mails on a schedule.
     *
     * So this is the second lock, applied at the last moment before a message
     * leaves. It cancels rather than redirects: a redirected message still
     * went somewhere, and somebody has to read it to notice it was wrong.
     *
     * `@dev.invalid` is blocked too, which is the point. Those are not real
     * people, but each one is a hard bounce against the sending domain.
     */
    'mail_allowed_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MAIL_ALLOWED_DOMAINS', '')),
    ))),

    /*
     * Who gets the overnight operations report.
     *
     * The Yii version hardcodes two named individuals in the command itself,
     * which is how a report keeps going to somebody who has left. Empty by
     * default: with nobody configured the command says so and sends nothing,
     * rather than mailing a default address that may be a mailing list.
     */
    'ops_report_emails' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OPS_REPORT_EMAILS', '')),
    ))),

    /*
     * reCAPTCHA v2 ("I'm not a robot"), on the website's contact form.
     *
     * Only that form uses it — the app has no captcha and cannot show one.
     * With no secret configured the check is off and App\Services\Recaptcha
     * says so in the log; the form still has its honeypot and its per-sender
     * rate limit. See App\Http\Controllers\Api\V1\ContactController for why
     * that is the default rather than refusing every message.
     *
     * The site key is not here: it is published in the page markup, so it
     * belongs to the website's configuration, not this one.
     */
    'recaptcha' => [
        'secret' => (string) env('RECAPTCHA_SECRET', ''),
        'timeout' => (int) env('RECAPTCHA_TIMEOUT', 5),
    ],

    /* How long a confirmation or recovery code stays usable, in seconds. */
    'confirm_within' => 86400,
    'recover_within' => 21600,

    /*
     * The codes the app asks people to type, for password reset and email
     * confirmation. See App\Services\AuthCodes.
     *
     * Six digits is a million possibilities, which is only safe because of
     * `max_attempts`: five wrong guesses and the code is dead and has to be
     * requested again. Lengthening the code is the wrong lever if these ever
     * feel too weak — raising the cost of a wrong guess is the right one,
     * and a longer code mostly buys mistyping.
     */
    'auth_codes' => [
        'length' => (int) env('AUTH_CODE_LENGTH', 6),
        'max_attempts' => (int) env('AUTH_CODE_MAX_ATTEMPTS', 5),
    ],

    /*
     * The daily digest telling a land owner what is waiting for them.
     *
     * **Off by default**, for the same reason as the confirmation reminders:
     * it reports current state rather than acting on it, so running it beside
     * the Yii requests cron sends every owner two digests a day.
     *
     * `action_url_base` is the sore point. The old digest carried Accept and
     * Deny buttons pointing at `canadianlandaccess.com/requests/process`,
     * which is a page on the application being retired. Those links are not a
     * hole — that action checks the session and that the caller manages the
     * listing — but they stop working when the site does.
     *
     * Null means the digest tells owners to open the app instead, which is
     * always true. Set it to a base URL once somewhere can serve
     * `?status=&id=` behind a login, and the buttons come back without a code
     * change. Shipping a link that is about to break is the one option not
     * taken.
     */
    'owner_digest' => [
        'enabled' => (bool) env('OWNER_DIGEST_ENABLED', false),
        'booking_window_days' => (int) env('OWNER_DIGEST_BOOKING_DAYS', 7),
        'action_url_base' => env('OWNER_DIGEST_ACTION_URL') ?: null,
    ],

    /*
     * Nudging somebody who signed up and never confirmed their email.
     *
     * **Off by default, and this one must stay off until the Yii payments
     * cron is switched off.** Unlike the other ported jobs, this one cannot
     * run beside its counterpart: that cron sends its own reminder on the
     * same schedule and knows nothing about the record this one keeps, so
     * both running means two of every message.
     *
     * `days` is the account's age, in days, at each nudge — the same 2, 4 and
     * 6 the old job uses. A stage is recorded whether or not it is mailed, so
     * an account that becomes due for several at once gets the latest one
     * rather than all of them.
     */
    'confirmation_reminders' => [
        'enabled' => (bool) env('CONFIRMATION_REMINDERS_ENABLED', false),
        'days' => [2, 4, 6],
    ],

    /*
     * The thank-you note after a visit, and how recent a checkout has to be
     * to still deserve one.
     *
     * `requests.send_app_review_email` is set to 1 when somebody checks out —
     * by this application and by the old API — and the Yii services cron is
     * supposed to set it to 2 and send the mail. **It never has.** 1,292 rows
     * are sitting at 1, from July 2024 to November 2026, and not one has ever
     * reached 2.
     *
     * So this window is not a nicety. Without it, the first run of the ported
     * job would mail everyone who has visited a property in the last two and
     * a half years to ask how their trip went. Rows older than this are left
     * where they are rather than sent; clearing that backlog is a separate
     * decision, recorded in docs/retiring-the-yii-app.md.
     */
    'app_review' => [
        'within_days' => (int) env('APP_REVIEW_WITHIN_DAYS', 7),
    ],

    /*
     * How long a land owner has to answer a booking request before it
     * expires, in hours.
     *
     * The Yii application expires these twice, at different thresholds, and
     * has done for years: ServicesController::updatePendingRequests() at 24
     * hours and RequestsController::expirePendingNotifications() at 36. The
     * 24-hour job always wins, so the 36-hour rule has never fired — dead
     * code that reads as live.
     *
     * 36 is the deliberate choice (Suresh, 2026-12-10): it gives a request
     * made late in the evening a full calendar day on the owner's screen,
     * which 24 does not.
     *
     * Note that the mail for an imported listing used to state a 48-hour
     * window, matching neither job. It now states this value, so the promise
     * and the behaviour cannot drift apart again.
     */
    'request_expiry_hours' => (int) env('REQUEST_EXPIRY_HOURS', 36),

    /* An unconfirmed account keeps working for this long after signing up. */
    'guest_days' => 7,

    /*
     * Whether this application enforces the end of that grace period.
     *
     * It does not today, and that is the point of the flag. `guest_days` is
     * written into `guest_expiry_at` at signup and then read by nobody here:
     * `allowsGuest()` asks only whether `allow_guest` is 1. What actually
     * ends the grace period is the Yii application's nightly `php yii
     * payments` job, whose blockLoginForUnverifiedUsers() sets
     * `allow_guest = 0` and issues a new `auth_key` once the expiry has
     * passed.
     *
     * So the one security control this application leans on the old one for
     * is the one that stops an unconfirmed account logging in forever. Turn
     * this on and the expiry is honoured here too, at which point the job
     * going away — or simply failing quietly — stops mattering.
     *
     * Off by default because switching it on changes login for the mobile
     * app as well as the website, and because a handful of accounts that
     * signed up in the last seven days are sitting inside the grace period
     * at any moment. It is a decision, not a default.
     */
    'enforce_guest_expiry' => (bool) env('CLAS_ENFORCE_GUEST_EXPIRY', false),

    /*
     * What things cost, and what a subscription of each type is.
     *
     * This is the only source of truth for this application. Nothing here
     * reads the Yii application's `config/params.php` or checks a price
     * against it at runtime: the two applications are separate deployments
     * that happen to share a database, and a runtime dependency on the old
     * one would outlive it. The values below were copied across once, from
     * the production environment file, and from here on they are changed
     * here.
     *
     * Noted because it matters when comparing the two: the Yii base
     * `config/params.php` carries a stale map with only types 1-3 and type 3
     * at 69.99, which every environment file then overrides with types 1-5
     * and type 3 at 9.99. Production uses the override. The figures here
     * follow the override, not the base file.
     */
    'subscriptions' => [
        /*
         * `user_subscription.subscription_type`. The id is what the column
         * holds; both applications write it, so the numbers are fixed.
         *
         * `renews` says whether the old Yii renewal cron would charge it: it
         * selects types 3, 4 and 5 only, so 1 and 2 are legacy and no longer
         * renew. Keep them listed anyway — 892 rows carry them and their
         * entitlement still has to be read.
         *
         * `amount` is per charge, not per month: type 2 is six months at
         * 8.99 a month, which the old code expressed as a multiplication at
         * the point of sale.
         */
        'types' => [
            1 => ['name' => 'Monthly', 'period' => 'P1M', 'amount' => '29.99', 'renews' => false, 'sold' => false],
            2 => ['name' => '6 Months', 'period' => 'P6M', 'amount' => '53.94', 'renews' => false, 'sold' => false],
            3 => ['name' => 'Annual', 'period' => 'P1Y', 'amount' => '9.99', 'renews' => true, 'sold' => true],
            4 => ['name' => 'Annual - Guide', 'period' => 'P1Y', 'amount' => '9.99', 'renews' => true, 'sold' => true],
            5 => ['name' => 'Annual', 'period' => 'P1Y', 'amount' => '9.99', 'renews' => true, 'sold' => true],
        ],

        /*
         * What a new property-access subscription includes for free.
         *
         * Both the paid and the free path in the old API created a year of
         * WMU and fishing-lands access alongside the main subscription, at
         * 0.00 with txn_number 'FREE ADD-ON'. That is why those two tables
         * hold hundreds of rows and almost no approved payments: they are
         * mostly add-ons, not a product that never sold.
         */
        'free_addons' => [
            'wmu_subscription' => ['period' => 'P1Y', 'order_prefix' => 'CLAS-WMU-ORDER'],
            'fishing_lands_subscription' => ['period' => 'P1Y', 'order_prefix' => 'CLAS-FISHING-ORDER'],
        ],

        /*
         * Renewals, for the subscriptions this API owns.
         *
         * The old cron charged on exactly two days: the expiration date
         * itself, and seven days later. Any other day it skipped the row
         * entirely. So a cron that did not run on one of those two dates —
         * a deploy, a server restart, a failed run — never charged that
         * subscription at all, and the expiry sweep then expired it a week
         * later. Nothing recorded that a renewal had been missed rather than
         * declined.
         *
         * Here the grace period is the same seven days and the attempt cap is
         * the same two, but an attempt happens on any day inside the window
         * where one has not already been made. A missed run costs a day, not
         * the renewal.
         */
        'renewal' => [
            'grace_days' => (int) env('RENEWAL_GRACE_DAYS', 7),
            'max_attempts' => (int) env('RENEWAL_MAX_ATTEMPTS', 2),

            /*
             * Which book the renewal scheduler selects, and which it may charge.
             *
             * Two switches, not one, and the order they are turned on is the
             * whole handover plan:
             *
             * 1. `gateways` gains 'moneris'. The scheduler now *lists* the
             *    Moneris rows it would take, and `--dry-run` can be diffed daily
             *    against what the Yii cron actually charged. Nothing is charged
             *    here, even on a real run, because of the second switch.
             * 2. `charge_moneris` is set. This application takes the book over,
             *    and the Yii cron must be switched off in the same breath or
             *    subscribers are charged twice.
             *
             * Step 1 is safe in January. Step 2 belongs in the first week of
             * February, when 11 renewals fall due rather than 32 — see
             * docs/retiring-the-yii-app.md.
             *
             * The two selections will not produce identical lists, and that is
             * the point of diffing them. The Yii cron charges on exactly two
             * days — the expiry date, and seven days later — so a run it misses
             * drops that attempt for good. This one takes any day inside the
             * grace window where an attempt has not already been made, so it
             * should be a superset, and every extra row should be one the old
             * cron let slip.
             */
            'gateways' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('RENEWAL_GATEWAYS', 'stripe')),
            ))),

            'charge_moneris' => (bool) env('RENEWAL_CHARGE_MONERIS', false),
        ],

        /*
         * Telling a subscriber before the card is charged.
         *
         * The Yii application has this too, in `sendExpiryReminder()`, and it
         * has been commented out since 14 May 2024 (commit 7370d58e, "remove
         * sending expiry reminder emails"). So for two years the first a
         * subscriber heard of a renewal was the receipt for a charge already
         * taken, which is what customers have been writing in about.
         *
         * `gateways` is why this is not simply the Stripe scheduler's job.
         * Charging a Moneris row from here would be a disaster — that is what
         * the `auto_renew = 0` invariant exists to prevent — but *reminding*
         * one costs nothing and touches no money, so this API can close the
         * gap for the whole book without a line changing in the frozen Yii
         * application. Every subscriber on the old gateway gets their notice
         * from here.
         *
         * **That is safe only while the Yii reminder stays switched off.**
         * Uncommenting line 35 of its `commands/PaymentsController.php` would
         * have both applications mailing the same people. If it is ever
         * switched back on, drop 'moneris' from this list — or, better, leave
         * it off there, since this one knows what it has already sent and
         * that one does not. docs/moneris-to-stripe-migration.md records the
         * pair of invariants together.
         */
        /*
         * Which rows the expiry sweep covers.
         *
         * Stripe only today, because the Yii payments job sweeps the whole
         * book on its own schedule and does not filter on gateway. Both
         * running would be harmless to the data — expiring an expired row
         * computes the same answer — but each sends the subscriber a
         * "your subscription has ended" mail, and they would get two.
         *
         * Add 'moneris' the day that job is switched off. That is the entire
         * migration of it: the sweep, its seven-day grace and its cascade
         * into the three add-on tables are already here, and already fix the
         * old one's habit of expiring only the first add-on row per user.
         * docs/retiring-the-yii-app.md tracks the rest of that handover.
         */
        'expiry' => [
            'gateways' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('SUBSCRIPTION_EXPIRY_GATEWAYS', 'stripe')),
            ))),
        ],

        'reminder' => [
            'days_before' => (int) env('RENEWAL_REMINDER_DAYS', 7),

            'gateways' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('RENEWAL_REMINDER_GATEWAYS', 'stripe,moneris')),
            ))),
        ],

        /*
         * The three add-on products, each sold on its own.
         *
         * A year of each comes free with a property-access subscription (see
         * free_addons above); these endpoints are for buying one separately,
         * or again after the free year has run out.
         *
         * All three were near-identical controllers in the old API — 346 to
         * 355 lines each, differing in the table, the price key and the
         * error message. One definition here, one code path.
         */
        'products' => [
            'wmu' => [
                'name' => 'WMU Layer',
                'table' => 'wmu_subscription',
                'transactions' => 'wmu_subscription_transactions',
                'amount' => '4.99',
                'period' => 'P1Y',
                'order_prefix' => 'CLAS-WMU-ORDER',
            ],
            'dark_mode' => [
                'name' => 'Dark Mode / Privacy',
                'table' => 'darkmode_subscription',
                'transactions' => 'darkmode_subscription_transactions',
                'amount' => '49.99',
                'period' => 'P1Y',
                'order_prefix' => 'CLAS-DARKMODE-ORDER',
            ],
            'fishing_lands' => [
                'name' => 'Fishing Lands Regulations',
                'table' => 'fishing_lands_subscription',
                'transactions' => 'fishing_lands_subscription_transactions',
                'amount' => '4.99',
                'period' => 'P1Y',
                'order_prefix' => 'CLAS-FISHING-ORDER',
            ],
        ],

        /* The type a new property-access subscription is created as. */
        'default_type' => 5,
    ],

    /*
     * Promotional codes.
     *
     * Two defects in the old implementation, both of which the data shows
     * were exercised, so both are fixed here:
     *
     * **`promo_codes.type` was ignored.** Any code present in the table gave
     * 100% off. The column has three values — onetime, annual50, sales100 —
     * and 300 `annual50` codes were therefore granting a free year instead of
     * half off. `rates` below is what each type means.
     *
     * **`used` was never checked.** The old code incremented it and never
     * read it, so a code could be redeemed without limit. One code named
     * `onetime` has been used 28 times, another 7, two more twice. `single_use`
     * is the list of types that may be redeemed once.
     *
     * Honouring the type is a behaviour change for codes already in
     * circulation: 298 unused `annual50` codes become 50% off rather than
     * free. That is what the column says they are, and the old behaviour was
     * a mispricing, but it is a change customers could notice.
     */
    'promocodes' => [
        /*
         * Codes that are not rows in `promo_codes` at all — the old
         * controller special-cased these three literals. Kept, because they
         * have been handed out, but as configuration rather than an `if`.
         */
        'fixed' => [
            'ABP20' => 20,
            'LO20' => 20,
            'WSG20' => 20,
        ],

        /* Percentage off, per `promo_codes.type`. */
        'rates' => [
            'onetime' => 100,
            'annual50' => 50,
            'sales100' => 100,
        ],

        /* Types that may only be redeemed once. */
        'single_use' => ['onetime'],

        /*
         * Fixed codes the *signage* checkout accepted and the subscription
         * one did not.
         *
         * The old `actionPromocode` in ManageListings had its own ladder:
         * the same three 20% literals, plus `FREELISTING` at 100%. Kept
         * separate rather than merged into `fixed`, because merging would
         * quietly make FREELISTING work against subscriptions too, which it
         * never did.
         */
        'signage_fixed' => [
            'FREELISTING' => 100,
        ],
    ],

    'prices' => [
        /* What the app shows on the subscription screen. */
        'property_access' => [
            [
                'id' => 5,
                'name' => '12 MONTH ACCESS',
                'label' => '$9.99/YEAR',
                'description' => 'You can enter multiple lands multiple times for 12 months.',
                'amount' => '9.99',
            ],
        ],
        'wmu' => ['annual' => '4.99', 'AB' => '4.99', 'SK' => '4.99'],
        'dark_mode' => ['annual' => '49.99'],
        'fishing_lands' => ['annual' => '4.99'],
    ],

    'signage_options' => [
        ['id' => 1, 'name' => 'Red Access Sign', 'image' => 'red-sign.png', 'price' => 49.99],
        ['id' => 2, 'name' => 'Black Boundary Sign', 'image' => 'signage-black.png', 'price' => 49.99],
        ['id' => 3, 'name' => 'Decals', 'image' => 'decals-sign.png', 'price' => 13.99],
        ['id' => 4, 'name' => 'Large Sign', 'image' => 'large-sign.png', 'price' => 399.99],
    ],

    /*
     * Ordering physical signs: how many may be bought, and what shipping
     * costs.
     *
     * **The shipping price is computed here, never accepted from the
     * caller.** The old `update-shipping-cost` took a string of the form
     * `Fedex@@@Fedex Ground@@@24.50`, split it on `@@@` and used the third
     * part as the shipping amount — which then went into `total_amount`,
     * which is the figure `update-payment` charged. A caller could post
     * `Fedex@@@Fedex Ground@@@0.00` and pay nothing for shipping, or a
     * negative amount and reduce the whole order. It also indexed `[2]`
     * with no check, so a string without separators was a PHP notice and a
     * shipping cost of zero.
     *
     * Here the caller names a method and the price comes from this table.
     * The stored `signage_shipping_method` keeps the old `@@@` format so the
     * web admin keeps reading it, but the string is rebuilt from these
     * values rather than echoed back.
     */
    'signage' => [
        /* Guards against a typo or a hostile quantity becoming an order. */
        'max_qty_per_option' => (int) env('SIGNAGE_MAX_QTY', 500),

        'shipping' => [
            /*
             * Collect in person, at no charge.
             *
             * The old shipping component had exactly this line written and
             * commented out. It is the one rate nobody has to look up, and
             * without it a deployment with no rate card could not complete
             * an order at all.
             */
            'pickup' => [
                'enabled' => (bool) env('SIGNAGE_PICKUP', true),
                'carrier' => 'CUSTOMER_PICKUP',
                'service' => 'Customer Pickup',
                'amount' => '0.00',
            ],

            /*
             * The carrier rate card. **Empty on purpose.**
             *
             * The old application quoted live FedEx rates through their
             * Rate Service v28 SOAP API — see `calculateSignageShipping()`
             * in the Yii `GlobalComponent`. That API is FedEx's retired
             * Web Services interface, its credentials are among the secrets
             * waiting to be rotated, and it is not ported here.
             *
             * Nothing invents a price to stand in for it. An empty table
             * means the only shipping option offered is pickup, which is
             * honest; a made-up rate would be a number somebody ships and
             * then loses money on. Supply the real card here, or reinstate a
             * live quote behind the same service, before signs can be
             * posted.
             *
             * Each entry:
             *   code      stable identifier, used by the app
             *   carrier   what goes in the stored `@@@` string
             *   service   the name shown to the customer
             *   base      charged once per order
             *   per_item  charged for each sign
             *   provinces optional allowlist of destination provinces
             *
             * ---------------------------------------------------------------
             * **The figures below are derived, not quoted. Confirm one real
             * FedEx quote against them before go-live.**
             *
             * They come from the only shipments in the database that record
             * both a destination and an amount — all 2023, all FedEx Ground,
             * from the Lethbridge shipping address the old code used:
             *
             *   land 8199   Pincher Creek, AB   5 signs   $155.65  ($31.13 ea)
             *   land 11242  Drumheller, AB      1 sign     $47.37
             *   land 11218  Calgary, AB         1 sign     $21.11
             *   land 11223  Montney, BC         1 sign     $61.60
             *
             * Uplifted roughly 19% for three years of FedEx general rate
             * increases, then rounded up. `base` is zero because the old
             * quote sent **one package per sign** (2 lb, 10x10x3 in), so the
             * cost really is close to linear in the sign count — there is no
             * shared carton to amortise.
             *
             * Two things these rates cannot do, and nobody should expect
             * them to:
             *
             * - **A flat card over-charges cities and under-charges the
             *   bush.** Calgary cost $21 and Drumheller $47 for the same one
             *   sign, because rural postal codes carry a delivery-area
             *   surcharge. A single AB number cannot be right for both. These
             *   are set to cover the rural case, so an urban order pays more
             *   than it costs. That is a pricing decision, not a measurement.
             * - **They assume every sign is a small sign.** The old quote
             *   used 2 lb / 10x10x3 for *every* line, including the $399.99
             *   Large Sign — so the historical figures understate what a
             *   large sign actually costs to post, and so do these.
             *   **Accepted, 2026-11-10:** large signs are rare, so the
             *   shortfall is not worth a per-item rate. Revisit if they
             *   start selling — the shape to add is a per-signage-type
             *   multiplier, since the cost difference is the carton, not
             *   the destination.
             * ---------------------------------------------------------------
             */
            'rates' => [
                [
                    'code' => 'GROUND_AB',
                    'carrier' => 'Fedex',
                    'service' => 'FedEx Ground',
                    'base' => '0.00',
                    'per_item' => '40.00',
                    'provinces' => ['AB'],
                ],
                [
                    'code' => 'GROUND_WEST',
                    'carrier' => 'Fedex',
                    'service' => 'FedEx Ground',
                    'base' => '0.00',
                    'per_item' => '75.00',
                    'provinces' => ['BC', 'SK'],
                ],
                [
                    'code' => 'GROUND_EAST',
                    'carrier' => 'Fedex',
                    'service' => 'FedEx Ground',
                    'base' => '0.00',
                    'per_item' => '95.00',
                    'provinces' => ['MB', 'ON', 'QC', 'NB', 'NS', 'PE', 'NL'],
                ],
                [
                    'code' => 'GROUND_NORTH',
                    'carrier' => 'Fedex',
                    'service' => 'FedEx Ground',
                    'base' => '0.00',
                    'per_item' => '140.00',
                    'provinces' => ['YT', 'NT', 'NU'],
                ],
            ],
        ],
    ],

    /*
     * Reasons a booking can be made for.
     *
     * `request_reasons` is what a private listing offers; an open property
     * offers a different set, because its allowances are counted per activity
     * (see App\Services\BookingSubmission::ACTIVITY_LIMITS, which must stay in
     * step with `open_property_request_reasons`).
     */
    'request_reasons' => [
        'Hunting', 'Fishing', 'Research/Education', 'Institutional',
        'Photography', 'Sales', 'Consumer', 'Farming',
    ],

    'open_property_request_reasons' => [
        'Foot Access', 'Hunting', 'Fishing', 'OHV', 'Horse', 'SnowMobile',
    ],

    'open_property_activity_types' => [
        'ATV', 'SnowMobile', 'Motorised Vehicles',
    ],

    /*
     * Where listing photos live.
     *
     * Writing and reading are two questions, so they are two settings.
     *
     * `photos_disk` is where an upload is written: a filesystem disk, defined
     * in `config/filesystems.php`, so moving the photos to an object store is
     * a disk swap and not a change in this application. `photos_url` is where
     * clients read them back from, which the API puts into every response so
     * no client assembles a path of its own.
     *
     * Only by accident are those the same place today — the old Yii app's
     * document root, which this API writes into directly because the two run
     * on one host. That ends when this API moves to its own subdomain, which
     * is planned. On the day the photos move, these two values change and
     * nothing else does.
     */
    'uploads' => [
        'photos_disk' => env('PHOTOS_DISK', 'photos'),

        'photos_url' => env(
            'PHOTOS_URL',
            rtrim((string) env('LEGACY_WEB_URL', 'https://canadianlandaccess.com'), '/').'/uploads/photos',
        ),

        /* What a photo may be. The old endpoint checked neither. */
        'photo_max_bytes' => (int) env('PHOTO_MAX_BYTES', 10 * 1024 * 1024),
        'photo_types' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],

        /* The two derived sizes the app expects beside each original. */
        'photo_sizes' => [
            'list_' => [400, 200],
            'detail_' => [800, 400],
        ],
    ],

    /*
     * Coordinates a map centred itself on, which arrive looking like a
     * position but are not one. The first pair is the old web app's default
     * map centre, hardcoded in ten of its views and also the coordinate of
     * the Waldron listing; the second is the marketplace map's. A profile
     * holding one of these is treated as having no position at all, and a
     * client sending one has it dropped rather than stored. The Position
     * class in App\Support\V1 explains why, and what the data holds today.
     */
    'position' => [
        'placeholders' => [
            [49.90261265, -114.12588656],
            [54.4217013, -119.4839251],
        ],
    ],

    /* What the app offers at check-out, grouped as the picker shows them. */
    'checkout_categories' => [
        'Big Game' => [
            'Elk (A)', 'Elk (AL)', 'Moose (A)', 'Moose (AL)', 'Mule Deer (A)',
            'Mule Deer (AL)', 'Whitetail (A)', 'Whitetail (AL)', 'Sheep',
            'Mountain Goat',
        ],
        'Migratory/Non-Migratory' => [
            'Geese', 'Ducks', 'Partridge', 'Pheasant', 'Grouse', 'Crane',
        ],
        'Predation' => [
            'Bear', 'Wolf', 'Cougar', 'Coyote', 'Bobcat', 'Red fox',
        ],
        'Fur-Bearing/Trapping' => [
            'Badger', 'Porcupine', 'Squirrel', 'Rabbit', 'Raccoon', 'Skunk',
            'Woodchuck', 'Muskrat', 'Beaver', 'Martin', 'Coyote', 'Wolf',
            'Red fox', 'Lynx', 'Mole', 'Bobcat',
        ],
        'Wildlife Management' => [
            'Elk (either sex)', 'Mule deer (either sex)',
            'Whitetail (either sex)', 'Geese', 'Bear', 'Coyote', 'Wolf',
            'Gopher', 'Rabbit', 'Beaver', 'Wild pig',
        ],
    ],
];
