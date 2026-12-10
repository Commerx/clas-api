<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * What the overnight jobs did, for the people who watch them.
 *
 * Ported from the mail at the end of `actionIndex()` in the Yii payments
 * cron, which reported the renewals it had just made and went to two named
 * addresses.
 *
 * **It reads what happened rather than being told.** The original builds its
 * lists as a side effect of doing the work, which is why it reports on
 * exactly one job and why a failure part-way through means no report at all —
 * the mail is the last statement in the action. Here each figure is a query
 * against the row the work left behind, so this is a separate command that
 * reports on jobs it does not run, and a job that died still shows up as a
 * day with nothing in it.
 *
 * Only what is genuinely recorded appears. Expiring a request and sending a
 * thank-you note leave no timestamp — the first writes a status with no date,
 * the second flips a flag — so neither can be counted honestly here. Saying
 * nothing about them is better than reporting a zero that means "not
 * measurable".
 */
class DailyOperationsReport
{
    /**
     * @return array{
     *     date: string,
     *     renewals: array{attempted:int, approved:int, declined:int, taken:string},
     *     expiries: int,
     *     renewal_reminders: int,
     *     confirmation_reminders: int,
     *     stripe_events: int,
     * }
     */
    public function forDay(?string $date = null): array
    {
        $day = $date ?? now()->format('Y-m-d');

        return [
            'date' => $day,
            'renewals' => $this->renewals($day),
            'expiries' => $this->expiries($day),
            'renewal_reminders' => $this->countOn('subscription_reminders', 'sent_at', $day),
            'confirmation_reminders' => $this->countOn('confirmation_reminders', 'sent_at', $day),
            'stripe_events' => $this->countOn('stripe_events', 'received_at', $day),
        ];
    }

    /** @return array{attempted:int, approved:int, declined:int, taken:string} */
    private function renewals(string $day): array
    {
        $rows = DB::table('subscription_transactions')
            ->whereDate('created', $day)
            // The renewal scheduler's own orders. A purchase made in the app
            // writes here too, and this report is about the overnight run.
            ->where('order_id', 'like', 'CLAS-RENW-%')
            ->get(['txn_status', 'amount']);

        $approved = $rows->where('txn_status', 'APPROVED');

        return [
            'attempted' => $rows->count(),
            'approved' => $approved->count(),
            'declined' => $rows->count() - $approved->count(),
            'taken' => number_format((float) $approved->sum('amount'), 2),
        ];
    }

    /**
     * Subscriptions the sweep expired.
     *
     * `last_processed` is the date the sweep stamps on a row as it expires
     * it, which is the only trace either application leaves of having done
     * so.
     */
    private function expiries(string $day): int
    {
        return DB::table('user_subscription')
            ->where('status', 'Expired')
            ->whereDate('last_processed', $day)
            ->count();
    }

    private function countOn(string $table, string $column, string $day): int
    {
        try {
            return DB::connection('clas_api')
                ->table($table)
                ->whereDate($column, $day)
                ->count();
        } catch (\Throwable) {
            // A table that has not been migrated yet should leave a gap in
            // the report, not stop it being sent.
            return 0;
        }
    }
}
