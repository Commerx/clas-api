<?php

return [

    'google' => [
        // Only used to resolve a timezone name for a coordinate, cached
        // forever per location. Rotate the key that was hardcoded in the
        // Yii app before reusing it here.
        'timezone_key' => env('GOOGLE_TIMEZONE_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    /*
     * Stripe. Phase 1 of the Moneris-to-Stripe move takes new customers
     * here while the Yii application keeps charging the existing book
     * through Moneris; docs/moneris-to-stripe-migration.md has the plan.
     *
     * A secret key alone does not enable payments: it must also be a key
     * this deployment is willing to use. `StripeGateway::isConfigured()` is
     * what the endpoints check, and it returns false for a live key unless
     * the prefix list below says otherwise.
     *
     * Two prefixes mean "a test key", not one. Stripe has folded standard
     * and restricted keys into a single kind it calls a secret key, and a
     * key created under that scheme carries the restricted prefix — so a
     * sandbox key is `sk_test_` on older accounts and `rk_test_` on newer
     * ones, for the same thing. Both are admitted; neither can touch real
     * money. Stripe also now advises against plain secret keys for new
     * integrations, so `rk_test_` is what a new account will hand you.
     */
    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),

        /*
         * Which key prefixes this deployment accepts. Test mode is the
         * default everywhere, so a live key has to be opted into by naming
         * it here — a deployment cannot start charging real cards because
         * somebody pasted the wrong key into .env. Widening this to a
         * `_live_` prefix is the single switch that makes charges real, so
         * it belongs in a deliberate deployment step and nowhere else.
         */
        'allowed_key_prefixes' => array_filter(array_map('trim', explode(',', (string) env(
            'STRIPE_ALLOWED_KEY_PREFIXES',
            'sk_test_,rk_test_',
        )))),

        /* The currency every amount is charged in. */
        'currency' => env('STRIPE_CURRENCY', 'cad'),
    ],

    /*
     * Pipedrive, the CRM the Yii requests cron pushes new users into.
     *
     * **A split across two API versions, and not by choice.** Pipedrive
     * deprecated the v1 Persons endpoints in April 2025 and put them out of
     * support on 1 August 2026 — they still answer, but Pipedrive states
     * they "may be changed or removed without further notice" and that fixes
     * land only in v2. Persons therefore moves to v2. Notes cannot: there is
     * no v2 Notes endpoint, and Notes is absent from the deprecation list,
     * so v1 remains its supported home. Checked 2026-12-10.
     *
     * The old integration hardcodes its API token in
     * `commands/RequestsController.php`. It is in the repository, in the
     * history, and on every machine with a clone. Rotate it when this takes
     * over — the value here is read from the environment and never committed.
     *
     * Off unless a token is configured, so no deployment starts writing to
     * the CRM by accident.
     */
    'pipedrive' => [
        'api_token' => env('PIPEDRIVE_API_TOKEN', ''),
        'company_domain' => env('PIPEDRIVE_COMPANY_DOMAIN', 'clas'),
        'timeout' => (int) env('PIPEDRIVE_TIMEOUT', 15),

        /* How many accounts one run pushes, as the old cron had it. */
        'batch' => (int) env('PIPEDRIVE_BATCH', 100),

        /*
         * Pipedrive's custom-field keys. Forty-character hashes, unchanged
         * between v1 and v2 — what changes is that v2 nests them under
         * `custom_fields` rather than sitting them at the root.
         *
         * Here rather than inline so the payload reads as fields with names.
         */
        'fields' => [
            'username' => '163193590f9da3dd7f6afe273ec908d6f146ce5a',
            'contact_type' => '5915c5fce008968acf0767d1a5deae69b47a22cc',
            'member_status' => '98190f6b0ba764edb54f8c94258c475d1eab86fd',
            'occupation' => '5828ab81b606456d0d7b19cc107b5d6d72050428',
            'address' => 'a327c67a624315ba2642729cfd0910108a96eccb',
            'subscription_start' => '3ac7fc64909ee2089a9bcf675facb95ac0442d66',
            'subscription_expiry' => '85088f4946164dfbfe2fee25022c490c1109f4fb',
            'subscription_amount' => '788773bcd53b7867ff81dbde6fbd3c2552b515bc',
            'subscription_type' => 'da9c6eb0400cea2418ceab109fdbf365774608fc',
        ],

        /* Pipedrive's own option ids, as the old cron uses them. */
        'options' => [
            'contact_type_member' => 24,
            'contact_type_landowner' => 18,
            'status_user' => 29,
            'status_landowner' => 30,
            'status_expired' => 31,
            'status_incomplete' => 32,
            'label_active' => 35,
            'label_expired' => 33,
            'label_incomplete' => 34,
        ],
    ],

    /*
     * Moneris, for the existing book only.
     *
     * Nothing new is sold through it and no card is added to its vault from
     * here. The one operation this application performs is `res_purchase_cc`
     * — spending a token the old application stored — so that the renewal
     * scheduler can take over from the Yii cron without the card file having
     * to move first. App\Services\Payments\MonerisVault is the whole of it.
     *
     * Empty by default. With no credentials the scheduler cannot select a
     * Moneris row to charge, which is the state every deployment should be
     * in until the handover is deliberate.
     *
     * `test_mode` points at Moneris's QA host. Useful for exercising the
     * wire format, and useless for rehearsing a real charge: production
     * vault tokens do not exist there.
     */
    'moneris' => [
        'store_id' => env('MONERIS_STORE_ID', ''),
        'api_token' => env('MONERIS_API_TOKEN', ''),
        'test_mode' => (bool) env('MONERIS_TEST_MODE', false),
        'timeout' => (int) env('MONERIS_TIMEOUT', 20),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
