<?php

namespace App\Services;

use App\Mail\VisitThankYou;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The thank-you note after somebody checks out of a visit.
 *
 * `requests.send_app_review_email` is set to 1 at checkout — by this
 * application's RequestsController and by the old API's — and the Yii
 * services cron is meant to set it to 2 and send the mail.
 *
 * **It never has.** 1,292 rows sit at 1, from July 2024 to November 2026, and
 * none has ever reached 2. The rows are not malformed: every one of them
 * passes the Yii model's required-field rules, so `save()` failing validation
 * does not explain it. The likeliest cause is the shape of that cron —
 * `updatePendingRequests()` runs first in the same action and sends mail
 * inside its loop, so one failed send aborts everything after it, this
 * included.
 *
 * Which is why the window below exists. Porting this faithfully and running
 * it once would mail everybody who has visited a property since July 2024 to
 * ask how their trip went.
 *
 * The claim is written before the send, as the original does: a crash
 * mid-batch then costs one person their note rather than mailing the whole
 * batch twice on the next run.
 */
class AppReviewEmails
{
    private const QUEUED = 1;

    private const SENT = 2;

    /**
     * Checkouts still waiting for their note, recent enough to send.
     *
     * @return array<int, object>
     */
    public function due(): array
    {
        $days = (int) config('clas.app_review.within_days');

        /*
         * No window means no sending.
         *
         * The query would send nothing anyway: `INTERVAL 0 DAY` makes the
         * bound `now`, and a negative makes it the future, so nothing is ever
         * recent enough. This early return exists for the log line — a
         * misconfiguration that silently stops the mail is worse than one
         * that says so — not because the behaviour would differ.
         */
        if ($days < 1) {
            Log::warning('App review mail is switched off: clas.app_review.within_days is below 1.', [
                'days' => $days,
            ]);

            return [];
        }

        return DB::table('requests as r')
            ->join('land as l', 'l.land_id', '=', 'r.land_id')
            ->join('user as u', 'u.id', '=', 'r.requester_id')
            ->leftJoin('profile as p', 'p.user_id', '=', 'u.id')
            ->where('r.send_app_review_email', self::QUEUED)

            /*
             * Recent checkouts only.
             *
             * The null check does no work — SQL compares NULL to a date as
             * NULL, so the window clause below already drops those rows, and
             * removing it leaves every test passing. It stays because a row
             * with no checkout time should visibly not be a candidate, but it
             * is documentation, not a guard.
             */
            ->whereNotNull('r.checkedout_datetime')
            ->whereRaw('r.checkedout_datetime >= DATE_SUB(NOW(), INTERVAL ? DAY)', [$days])

            ->orderBy('r.request_id')
            ->get([
                'r.request_id', 'r.checkedout_datetime',
                'u.email', 'p.name as requester_name', 'l.land_name',
            ])
            ->all();
    }

    /**
     * How many are queued but too old to send.
     *
     * Reported by the command rather than acted on: clearing the backlog
     * changes rows the Yii application also reads, so it is a decision, not
     * a side effect of running this.
     */
    public function backlog(): int
    {
        $days = max(1, (int) config('clas.app_review.within_days'));

        return DB::table('requests')
            ->where('send_app_review_email', self::QUEUED)
            ->where(function ($old) use ($days) {
                $old->whereNull('checkedout_datetime')
                    ->orWhereRaw('checkedout_datetime < DATE_SUB(NOW(), INTERVAL ? DAY)', [$days]);
            })
            ->count();
    }

    /**
     * Send them.
     *
     * @return array{due:int, sent:int, failed:int, backlog:int}
     */
    public function run(bool $dryRun = false): array
    {
        $due = $this->due();
        $sent = $failed = 0;

        foreach ($due as $row) {
            if ($dryRun) {
                continue;
            }

            // Claimed first. A send that dies after this costs one note; a
            // send that died before it would be retried for the whole batch.
            $claimed = DB::table('requests')
                ->where('request_id', $row->request_id)
                ->where('send_app_review_email', self::QUEUED)
                ->update(['send_app_review_email' => self::SENT]);

            // Another run — or the Yii cron, if it ever starts working — got
            // there first. Not an error, and not ours to send.
            if ($claimed === 0) {
                continue;
            }

            try {
                Mail::to($row->email)->send(new VisitThankYou(
                    requesterName: (string) ($row->requester_name ?? ''),
                    propertyName: (string) ($row->land_name ?? ''),
                ));

                $sent++;
            } catch (\Throwable $e) {
                $failed++;

                Log::warning('Visit thank-you could not be sent.', [
                    'request_id' => $row->request_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'due' => count($due),
            'sent' => $sent,
            'failed' => $failed,
            'backlog' => $this->backlog(),
        ];
    }
}
