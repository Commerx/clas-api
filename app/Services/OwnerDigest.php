<?php

namespace App\Services;

use App\Mail\OwnerDigest as OwnerDigestMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The daily note telling a land owner what is waiting for them.
 *
 * Ported from `sendRequestNotifications()` in the Yii requests cron: pending
 * requests on their listings, plus accepted bookings arriving inside the next
 * week. An owner with neither hears nothing.
 *
 * **Three queries, not one per owner.** The original runs two queries inside
 * a loop over every owner with an active listing — 52 owners is 105 queries
 * to send about five emails. Here the work is done in bulk and grouped in
 * memory.
 *
 * **Off by default.** This reports state rather than acting on it, so there
 * is no claim to make idempotent: running it beside the Yii cron simply sends
 * every owner two digests a day. `clas.owner_digest.enabled` is the switch,
 * to be turned on when that cron stops.
 *
 * The upcoming-bookings half keeps the original's `source IS NULL` filter —
 * only listings an owner entered themselves. An imported listing has no owner
 * reading this, so a reminder about visits to one would go to whoever happens
 * to hold the row.
 */
class OwnerDigest
{
    /**
     * Owners with something waiting, each carrying their two lists.
     *
     * @return array<int, object>
     */
    public function due(): array
    {
        if (! config('clas.owner_digest.enabled')) {
            return [];
        }

        $window = (int) config('clas.owner_digest.booking_window_days');

        if ($window < 1) {
            Log::warning('Owner digest booking window is below a day; bookings will be omitted.', [
                'days' => $window,
            ]);
        }

        $pending = $this->pendingRequests();
        $bookings = $window >= 1 ? $this->upcomingBookings($window) : [];

        $ownerIds = array_values(array_unique(array_merge(
            array_keys($pending),
            array_keys($bookings),
        )));

        if ($ownerIds === []) {
            return [];
        }

        $due = [];

        foreach ($this->owners($ownerIds) as $owner) {
            $owner->requests = $pending[$owner->id] ?? [];
            $owner->bookings = $bookings[$owner->id] ?? [];

            // An owner with no address cannot be told anything. Logged rather
            // than thrown: one unreachable owner must not stop the rest.
            if (empty($owner->email)) {
                Log::warning('Owner digest skipped: no address on the account.', [
                    'owner_id' => $owner->id,
                ]);

                continue;
            }

            $due[] = $owner;
        }

        return $due;
    }

    /**
     * Send them.
     *
     * @return array{due:int, sent:int, failed:int}
     */
    public function run(bool $dryRun = false): array
    {
        $due = $this->due();
        $sent = $failed = 0;

        foreach ($due as $owner) {
            if ($dryRun) {
                continue;
            }

            try {
                Mail::to($owner->email)->send(new OwnerDigestMail(
                    ownerName: (string) ($owner->name ?: $owner->email),
                    requests: $owner->requests,
                    bookings: $owner->bookings,
                    actionUrlBase: config('clas.owner_digest.action_url_base'),
                ));

                $sent++;
            } catch (\Throwable $e) {
                $failed++;

                Log::warning('Owner digest could not be sent.', [
                    'owner_id' => $owner->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['due' => count($due), 'sent' => $sent, 'failed' => $failed];
    }

    /** @return array<int, array<int, object>> keyed by owner id */
    private function pendingRequests(): array
    {
        return DB::table('requests as r')
            ->join('land as l', 'l.land_id', '=', 'r.land_id')
            ->join('user as u', 'u.id', '=', 'r.requester_id')
            ->leftJoin('profile as p', 'p.user_id', '=', 'u.id')
            ->where('r.status', 'Pending')
            ->where('l.active', 'Y')
            ->orderBy('r.request_date')
            ->get([
                'l.owner', 'r.request_id', 'r.request_date',
                'l.land_name', 'p.name as visitor_name',
            ])
            ->groupBy('owner')
            ->map(static fn ($rows) => $rows->values()->all())
            ->all();
    }

    /** @return array<int, array<int, object>> keyed by owner id */
    private function upcomingBookings(int $windowDays): array
    {
        return DB::table('requests as r')
            ->join('land as l', 'l.land_id', '=', 'r.land_id')
            ->join('user as u', 'u.id', '=', 'r.requester_id')
            ->leftJoin('profile as p', 'p.user_id', '=', 'u.id')
            ->where('r.status', 'Accepted')
            ->where('l.active', 'Y')
            // Owner-entered listings only, as the original has it: nobody is
            // reading this for an imported one.
            ->whereNull('l.source')
            ->whereRaw('r.request_date >= CURDATE()')
            ->whereRaw('r.request_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)', [$windowDays])
            ->orderBy('r.request_date')
            ->get([
                'l.owner', 'r.request_id', 'r.request_date',
                'l.land_name', 'p.name as visitor_name',
            ])
            ->groupBy('owner')
            ->map(static fn ($rows) => $rows->values()->all())
            ->all();
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, object>
     */
    private function owners(array $ids): array
    {
        return DB::table('user as u')
            ->leftJoin('profile as p', 'p.user_id', '=', 'u.id')
            ->whereIn('u.id', $ids)
            // A blocked owner is not being written to, and 0 is not blocked —
            // see User::isBlocked().
            ->where(function ($active) {
                $active->whereNull('u.blocked_at')
                    ->orWhere('u.blocked_at', '<=', 0);
            })
            ->orderBy('u.id')
            ->get(['u.id', 'u.email', 'p.name'])
            ->all();
    }
}
