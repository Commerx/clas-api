# Retiring the Yii application

The old application is not retired when its API is. Nine scheduled jobs still
run there, and two of them are not simple ports. This is what has to move,
in what order, and when.

Decided 2026-12-10. Go-live moved to the **first week of February 2027**.

## Why February

Renewals due per month, from `user_subscription`:

```
Dec  41   Jan  32   Feb  11   Mar   9   Apr  25   May  33
Jun  47   Jul  60   Aug 167   Sep 215   Oct 221   Nov 233
```

February and March carry **20 renewals between them** — the two quietest
months of the year. Going live in January puts 32 renewals through new
payment code in its first month; going live in February puts 11 through it,
then 9. If something is wrong, that is a number of people you can phone.

The real deadline is **August**, when volume arrives. Everything below has to
be settled and proven before then.

## What still runs there

| Job | Lives in | Status |
|---|---|---|
| End the pre-confirmation grace period | `PaymentsController` | **ported** — `clas:end-guest-access` |
| Confirmation reminders, days 2/4/6 | `PaymentsController` | **done** — inert until the Yii cron stops |
| Expire subscriptions 7 days past due | `PaymentsController` | **done** — one config value, see below |
| Daily payments summary email | `PaymentsController` | **done** — `clas:send-ops-report` |
| Expire stale pending requests | `RequestsController` + `ServicesController` | **done** — `clas:expire-requests`, 36h |
| Owner request digest | `RequestsController` | **done** — inert until the Yii cron stops |
| App-review emails after checkout | `ServicesController` | **done** — `clas:send-app-review-emails` |
| Pipedrive sync | `RequestsController` | **done** — `clas:sync-pipedrive`, inert until a token is set |
| **Moneris renewals** | `PaymentsController` | **charge path built**, selection gated — see below |

Not moving:

- **The ~20 provincial land importers.** One-shot loaders, each run once. They
  stay in the Yii repository; nothing schedules them.
- **The marketplace cart jobs.** The marketplace is dead: 10 orders, the last
  one in December 2021.
- **`BookingController`.** Its only call is commented out.

## Expiring subscriptions was already built

There was nothing to port. `SubscriptionRenewals::expireOutOfGrace()` already
does it — same seven-day grace, same cascade into the three add-on tables —
and it already fixes the old job's habit of expiring only the *first* add-on
row per user (`->one()`), which has left 4 users with a stale Active WMU row
and 2 with a stale fishing-lands row.

The only difference was a hardcoded `gateway = 'stripe'`. That is now
`clas.subscriptions.expiry.gateways`, Stripe-only by default. **Retiring the
Yii sweep is adding `moneris` to that list**, on the day the Yii cron is
switched off — not before, because both running would mail the subscriber
twice. Expiring an already-expired row is otherwise harmless.

Two things found while checking it:

- **363 subscriptions are Active and more than seven days past expiry** on the
  November copy. If the nightly job were running cleanly that number would be
  near zero. The likely cause is the structure itself: `processAnnualSubscriptions()`
  runs before `updateExpiredSubscriptions()` in the same command, so a Moneris
  timeout takes the sweep down with it. Worth confirming against production —
  if it holds there, those subscribers are being treated as Active past their
  term.
- **The cascade can destroy paid time, in principle.** It expires every Active
  add-on for the user regardless of that add-on's own expiry date, and all
  three are sold standalone. Today that is theoretical: **0** of the 351
  add-ons the sweep would touch are still inside their own term. Left as-is
  because both applications behave this way and changing it is a product
  decision, not a port.

## The two that are not simple ports

### Moneris renewals

`res_purchase_cc` is an HTTPS POST of an XML document to
`https://www3.moneris.com/gateway2/servlet/MpgRequest` carrying `store_id`,
`api_token`, `data_key`, `order_id`, `cust_id`, `amount` and `crypt_type=7`.
The Moneris PHP SDK is not needed and should not be used — it is PHP 5-era
code. The Vault `data_key` is scoped to the merchant, not to a server, so any
host with the credentials can charge it.

Two things that are not obvious:

- **Moneris stores can be IP-allowlisted.** A new server is a new address.
  Confirm this before the cutover, not during it.
- **It cannot be rehearsed.** Production data keys do not exist on Moneris's
  QA host, so the first real run is live money against real cards.

What can be rehearsed is the **selection**, which is where the bugs are. Write
the command dry-run first: it picks the rows and logs what it would charge,
charging nothing. Run it daily beside the Yii cron through January and diff
the two lists — that is 32 free comparisons before anything is at stake.

This is Option C in `moneris-to-stripe-migration.md`. **Built, and gated
behind two switches rather than one**, because selecting a row and charging
it are different risks:

| Switch | Effect |
|---|---|
| `RENEWAL_GATEWAYS=stripe,moneris` | the scheduler *lists* Moneris rows it would take |
| `RENEWAL_CHARGE_MONERIS=true` | it may actually charge them |

With the first on and the second off, `clas:renew-subscriptions --dry-run`
produces the daily list to diff against what the Yii cron charged — and even
a real run cannot take money from the old book. Turning the second on is the
handover, and the Yii cron must stop in the same breath.

`App\Services\Payments\MonerisVault` is the charge path: one `res_purchase_cc`
POST, no SDK. It is deliberately **not** a `PaymentGateway` — that interface
is about taking a card from a device and holding one, this spends a token the
old application stored, and the whole class is meant to be deleted when the
last Moneris subscriber lapses.

**The two lists will not match, and that is the point of diffing them.** The
Yii cron charges on exactly two days — `canProcessPaymentToday()` returns
true only when today *equals* the expiration date, or *equals* that date plus
seven. A run it misses drops that attempt permanently. This scheduler takes
any day inside the grace window where an attempt has not already been
recorded, so it should be a **superset**, and every extra row should be one
the old cron let slip. Given the 363 overdue subscriptions already on record,
expect extras.

Still unverified, and not verifiable from code: **whether the Moneris store
has an IP allowlist.** A new server is a new address. Confirm before the
first live charge.

### Pipedrive

A split, not a straight port. Checked 2026-12-10:

- **Persons must move to v2.** The v1 Persons endpoints were deprecated in
  April 2025 and have been **out of support since 1 August 2026** — still
  functional, but Pipedrive states they "may be changed or removed without
  further notice" and that fixes land only in v2.
- **Notes must stay on v1.** There is no v2 Notes endpoint. Notes is also
  absent from the deprecation list, so v1 Notes is not formally deprecated.

So the integration ends up addressing both versions. That is the evidence,
not a preference.

Also changing with v2: the API token moves from the `?api_token=` query
parameter to an `x-api-token` header; `phone`/`email` become `phones`/`emails`
arrays of objects; custom fields nest under `custom_fields` rather than
sitting at the root; numeric fields stop coercing strings. v2 costs roughly
half the rate-limit tokens of v1.

Worth confirming with Pipedrive directly whether Notes is coming to v2 before
building against v1 deliberately.

**Built.** `App\Services\PipedriveClient` addresses both versions — persons on
v2, notes on v1 — and `App\Services\PipedriveSync` rebuilds the payload rather
than copying it. That rebuild is the work: posting the old v1 body to v2 is
accepted in parts and silently drops the rest, so a person would arrive with
no address, no membership status and no subscription, and nothing would look
wrong from this side. The test asserts the shape field by field.

The token now travels in the `x-api-token` header instead of `?api_token=`,
which kept a live credential in every URL — and therefore in every access log
and error report that recorded one.

**Rotate the token before switching this on.** The old integration hardcodes
it at `commands/RequestsController.php`: it is in that repository, in its
history, and on every machine with a clone. `PIPEDRIVE_API_TOKEN` is empty by
default and the command says so and does nothing, so no deployment starts
writing to a shared CRM by accident.

## Two bugs to fix rather than port

**Pending requests are expired twice, at different thresholds.** — FIXED
`ServicesController::updatePendingRequests` expires them at 24 hours;
`RequestsController::expirePendingNotifications` at 36. The 24-hour job always
wins, so the 36-hour rule was dead code that read as live. **Decided: 36
hours**, so a request gets one full calendar day, and it is now one rule in
`clas.request_expiry_hours`.

A third number turned up while porting it: the mail for an imported listing
told the requester the window was **48 hours**, matching neither job. It now
states the configured value, so the promise and the behaviour cannot drift
apart again.

Also found: **9 requests are Pending and more than 48 hours old** on the
November copy. With 7,986 historically Expired, the job clearly used to work.
Together with the 363 overdue subscriptions, that is two independent
backlogs pointing at the same cause — jobs sharing one command, where one
failure stops the rest.

**Correction to an earlier claim in this document.** It said the 24-hour rule
"always wins" and the 36-hour one is dead code. That is not established. The
24-hour job lives in `ServicesController`, and the app-review backlog below
shows that controller's later steps have never completed — so it is equally
possible the 36-hour job has been the live one all along. Which of the two
has been running cannot be determined from the database: neither records
anything distinguishing. The 36-hour decision stands on its own merits
either way.

## The thank-you note has never been sent

`requests.send_app_review_email` is set to 1 at checkout — by this API and by
the old one — and the Yii services cron is meant to set it to 2 and send.

**1,292 rows sit at 1, from July 2024 to November 2026. None has ever reached
2.** The rows are not malformed: every one passes the Yii model's
required-field rules, so a silent `save()` failure does not explain it. The
likeliest cause is the shape of that action — `updatePendingRequests()` runs
first and sends mail inside its loop, so one failed send aborts everything
after it.

`clas:send-app-review-emails` replaces it, with a window
(`clas.app_review.within_days`, 7) that **deliberately excludes the backlog**.
Porting it faithfully and running it once would email everybody who has
visited a property since July 2024 to ask how their trip went.

What to do with those 1,292 rows is a decision, not a side effect:

- **Leave them at 1.** They stay invisible, but if the Yii cron ever starts
  working it sends all of them at once.
- **Set them to 2.** Marks them handled so neither application can send them.
  Loses nothing — the moment to thank those people passed long ago.

**Decided 2026-12-10: leave them at 1.** Nothing is written to the shared
table. The one risk this carries is worth stating: if the Yii services cron is
ever repaired *before* it is retired, it will send all 1,292 at once. Nothing
else can reach them — `clas:send-app-review-emails` holds anything outside its
window back by design.

**The renewal query filters `blocked_at IS NULL`.** A row holding `0` is not
null, so those subscribers are silently skipped for renewal — the same bug
fixed in v1 in November. Use `blocked_at > 0` as the block test.

## Order

1. **Now → January.** Port the seven ordinary jobs. Each is safe to run beside
   its Yii counterpart *except the confirmation reminders*, which would mail
   twice. That one is scheduled but inert: set
   `CONFIRMATION_REMINDERS_ENABLED=true` the day the Yii payments cron stops,
   and nothing else has to change.

   **All seven are done.** `clas:end-guest-access`, `clas:expire-requests`,
   `clas:send-app-review-emails`, `clas:send-confirmation-reminders`,
   `clas:send-owner-digest`, `clas:send-ops-report`, and the expiry sweep via
   `clas.subscriptions.expiry.gateways`.

   Four are live now and safe beside their Yii counterparts. Three wait on a
   switch, because they would duplicate mail rather than duplicate work:

   | Switch | Turns on |
   |---|---|
   | `CONFIRMATION_REMINDERS_ENABLED=true` | the signup nudges |
   | `OWNER_DIGEST_ENABLED=true` | the daily owner digest |
   | `SUBSCRIPTION_EXPIRY_GATEWAYS=stripe,moneris` | the expiry sweep over the whole book |

   Two more settings have no Yii equivalent and are empty by design:
   `OPS_REPORT_EMAILS` (nobody receives the overnight report until it names
   somebody) and `OWNER_DIGEST_ACTION_URL`.

**The digest's Accept and Deny buttons: going in the Next.js site**
(Suresh, 2026-12-10). They pointed at
`canadianlandaccess.com/requests/process`, a page on the application being
retired. They are not a hole — that action checks the session and that the
caller manages the listing — but they break with the site. Until the new
pages exist, `OWNER_DIGEST_ACTION_URL` stays unset and the digest tells
owners to open the app instead.

The contract that page has to meet, so the two are built to match:

```
<OWNER_DIGEST_ACTION_URL>?status=Accepted&id=<request_id>
<OWNER_DIGEST_ACTION_URL>?status=Declined&id=<request_id>
```

`status` is exactly `Accepted` or `Declined`, and `id` is
`requests.request_id`. The page needs a signed-in session, then calls
`POST /v1/requests/accept` or `POST /v1/requests/decline` with
`request_id` — note the parameter is **`request_id`**, not `id`. Both already
exist, both check that the caller owns or manages the listing, and both
answer 409 once a request has been decided, which is what an owner clicking
yesterday's email should see.

Setting the env var is then the whole of turning the buttons back on.
2. **January.** Moneris path in dry-run, diffed daily against the Yii cron.
3. **First week of February.** Moneris goes live. 11 renewals, then 9.
4. **Before August.** Yii box dark.

## Before the box goes dark

- The web surface can go **first and separately**. A cron needs PHP, the
  codebase and the database — not nginx. Shutting the vhost ends the
  unauthenticated profile write, the photo-upload file write, and the `$_POST`
  log dump that has already written a card number and CVV into `app.log.1`,
  while the remaining crons keep running on a host nobody can reach. That is a
  configuration change, and it does not wait for any of the above.
- Old app builds in the field still call v7. The API cannot stop before they
  have updated.
