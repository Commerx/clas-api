<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Renewals for the subscriptions this API owns, once a day.
 *
 * `withoutOverlapping` because a run that is still charging must not be
 * joined by a second one, and `onOneServer` so a multi-server deployment
 * charges each subscription once. The command is also safe to run by hand:
 * it counts attempts from the transaction rows already written, so running
 * it twice in a day cannot produce a second charge.
 *
 * The Yii application's own cron keeps renewing everything that is still on
 * Moneris. The two never select the same row — see
 * docs/moneris-to-stripe-migration.md.
 */
Schedule::command('clas:renew-subscriptions')
    ->dailyAt('07:15')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Reminders, an hour after the renewals.
 *
 * Later in the morning on purpose: a subscription renewing today is charged
 * by the run above, and the reminder window starts tomorrow, so by the time
 * this runs the day's renewals are settled and nobody can receive a "renews
 * on" notice and a receipt in the same hour.
 *
 * Unlike the renewal command this covers the Moneris book as well — the Yii
 * cron charges those, but its own reminder has been switched off since May
 * 2024 and this is what puts it back. `clas.subscriptions.reminder.gateways`
 * has the full note, including what must stay true in the Yii application
 * for it to be safe.
 */
Schedule::command('clas:send-renewal-reminders')
    ->dailyAt('08:15')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * End the pre-confirmation grace period, once a day.
 *
 * Ported from `blockLoginForUnverifiedUsers()` in the Yii payments cron.
 * Scheduled now rather than at cutover because the two are safe to run
 * together: whichever goes first clears the flag and the other finds nothing,
 * so this proves itself in production before the Yii cron is switched off.
 *
 * Early, and before the renewal run: an account whose access should have
 * ended this morning should not be able to spend the day in the app waiting
 * for a job that runs at lunchtime.
 */
Schedule::command('clas:end-guest-access')
    ->dailyAt('06:45')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Expire booking requests nobody answered, hourly.
 *
 * Hourly rather than daily because the window is measured in hours: a nightly
 * run would make the real window anything between 36 and 60 hours depending
 * on what time the request was made, which is the kind of drift that makes a
 * stated promise untrue.
 *
 * It finds nothing while the Yii cron still runs — that one expires at 24
 * hours, so nothing survives to 36 — which is what makes it safe to schedule
 * during the overlap. The 36-hour window takes effect when that job stops.
 */
Schedule::command('clas:expire-requests')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Thank people who have just checked out of a visit, hourly.
 *
 * Hourly rather than daily so the note arrives while the trip is still fresh.
 * The claim is a conditional update, so this is safe beside the Yii services
 * cron: whichever reaches a row first sends, and the other skips it.
 *
 * It will not clear the 1,292-row backlog that cron left behind — the window
 * in clas.app_review.within_days holds those back deliberately. See
 * docs/retiring-the-yii-app.md.
 */
Schedule::command('clas:send-app-review-emails')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Nudge accounts that never confirmed their email, once a day.
 *
 * Inert until CONFIRMATION_REMINDERS_ENABLED is set. Alone among the ported
 * jobs this one cannot run beside its Yii counterpart: that cron sends the
 * same nudge and knows nothing about what this records, so both running
 * means two of every message. Switch it on the day that cron stops.
 *
 * Daily, and after the guest-access sweep: an account whose grace period
 * ended this morning should not then be told to confirm before a date that
 * has passed.
 */
Schedule::command('clas:send-confirmation-reminders')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * The daily digest of what is waiting for each land owner.
 *
 * Inert until OWNER_DIGEST_ENABLED is set: it reports state rather than
 * acting on it, so running it beside the Yii requests cron gives every owner
 * two digests a day.
 */
Schedule::command('clas:send-owner-digest')
    ->dailyAt('08:30')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * What the overnight jobs did, mailed to whoever watches them.
 *
 * Last, and deliberately separate from the jobs it reports on. In the Yii
 * version this mail is the final statement of the action that also takes the
 * money, so a failure anywhere earlier means no report — exactly when one
 * would be most useful. Here it reads the rows the work left behind, so a job
 * that died still shows up, as a day with nothing in it.
 *
 * Sends nothing until OPS_REPORT_EMAILS names somebody.
 */
Schedule::command('clas:send-ops-report')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Push new accounts into the CRM, once a day.
 *
 * Inert until PIPEDRIVE_API_TOKEN is set. The old integration hardcodes its
 * token in the Yii repository, so rotate it rather than copying it across —
 * it is in that history and on every machine with a clone.
 *
 * Persons goes to Pipedrive v2 and notes stays on v1, which is not a choice:
 * v1 Persons has been out of support since August 2026 and there is no v2
 * Notes endpoint. docs/retiring-the-yii-app.md has the evidence.
 */
Schedule::command('clas:sync-pipedrive')
    ->dailyAt('09:30')
    ->withoutOverlapping()
    ->onOneServer();
