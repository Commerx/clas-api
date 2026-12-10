<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Closing booking requests the land owner never answered.
 *
 * The Yii application does this twice, and has for years:
 * `ServicesController::updatePendingRequests()` expires at 24 hours and
 * `RequestsController::expirePendingNotifications()` at 36. Both run from the
 * same nightly cron, Services first, so the 24-hour rule always wins and the
 * 36-hour one has never fired — dead code that reads as live, and two
 * different emails depending on which branch you believed.
 *
 * One rule here, in `clas.request_expiry_hours`, set to 36 so a request made
 * late in the evening gets a full calendar day on the owner's screen.
 *
 * **Safe to run beside the Yii cron, and it will do nothing while that cron
 * lives.** Theirs fires at 24 hours, so nothing ever survives to 36 for this
 * to find. That is the intended behaviour during the overlap: no double
 * emails, and the 36-hour window only takes effect when the old job stops.
 */
class RequestExpiry
{
    public function __construct(private RequestNotifier $notifier) {}

    /**
     * Requests still Pending past the window.
     *
     * The listing is joined in because the message depends on it — an
     * imported listing's requester is told something different from an
     * owner-managed one's.
     *
     * @return array<int, object>
     */
    public function due(): array
    {
        $hours = (int) config('clas.request_expiry_hours');

        /*
         * A window of zero or less would expire every pending request the
         * moment it was made. Treated as "switched off" rather than
         * "immediately", because the harm runs one way: a misconfiguration
         * that cancels every booking in the system is not recoverable by
         * fixing the setting afterwards.
         */
        if ($hours < 1) {
            Log::warning('Request expiry is switched off: clas.request_expiry_hours is below 1.', [
                'hours' => $hours,
            ]);

            return [];
        }

        return DB::table('requests as r')
            ->join('land as l', 'l.land_id', '=', 'r.land_id')
            ->where('r.status', 'Pending')

            /*
             * `requested_at` is a unix integer. A row holding 0 or null is
             * one whose submission time was never written — the same shape
             * as the `blocked_at = 0` bug, and a plain age test would read it
             * as 1970 and expire it instantly.
             */
            ->where('r.requested_at', '>', 0)
            ->whereRaw('r.requested_at <= ?', [time() - ($hours * 3600)])

            ->orderBy('r.request_id')
            ->get([
                'r.request_id', 'r.requester_id', 'r.land_id', 'r.request_date',
                'r.requested_at', 'r.status', 'r.landowner_comment',
                'l.land_name', 'l.source', 'l.contact_email', 'l.contact_phone',
                'l.allowed_activities_text', 'l.owner',
            ])
            ->all();
    }

    /**
     * Expire them, and tell whoever asked.
     *
     * @return array{due:int, expired:int, notified:int, failed:int}
     */
    public function run(bool $dryRun = false): array
    {
        $due = $this->due();
        $expired = $notified = $failed = 0;

        foreach ($due as $row) {
            if ($dryRun) {
                continue;
            }

            DB::table('requests')
                ->where('request_id', $row->request_id)
                // Still Pending: an owner who answered between the read above
                // and this write has decided it, and their decision stands.
                ->where('status', 'Pending')
                ->update(['status' => 'Expired']);

            $expired++;

            /*
             * The status is already saved. A send that throws must not undo
             * it or stop the rest of the batch — the request has run out
             * whether or not the message got through.
             */
            try {
                $this->notifier->timedOut($row, $row);
                $notified++;
            } catch (\Throwable $e) {
                $failed++;

                Log::warning('Request expired but the requester could not be told.', [
                    'request_id' => $row->request_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'due' => count($due),
            'expired' => $expired,
            'notified' => $notified,
            'failed' => $failed,
        ];
    }
}
