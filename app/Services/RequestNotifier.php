<?php

namespace App\Services;

use App\Mail\NewRequestForOwner;
use App\Mail\RequestCancelled;
use App\Mail\RequestDecided;
use App\Mail\RequestMovement;
use App\Mail\RequestTimedOut;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Who gets told when a booking changes hands.
 *
 * The controllers hand over the request and the listing; this resolves the
 * people from the database, so a transition does not have to know who needs
 * telling. Both applications write the same database, so a decision made
 * through either one notifies the same person in the same words — otherwise
 * owners would see bookings change with no explanation.
 *
 * A missing or empty address is logged and skipped rather than thrown: a
 * booking that has already been accepted should not come back as a 500
 * because the notice could not be addressed.
 */
class RequestNotifier
{
    public function decided(object $request, object $land, string $decision): void
    {
        $requester = $this->person((int) $request->requester_id);

        if (! $this->canSendTo($requester, 'decided', $request)) {
            return;
        }

        $this->send($requester->email, new RequestDecided(
            request: $request,
            requesterName: $requester->name ?? '',
            propertyName: $land->land_name ?? '',
            requestDate: $this->formatDate($request->request_date),
            decision: strtolower($decision),
            // The listing's own rules, shown only on an acceptance.
            rules: $land->allowed_activities_text ?? null,
            // Empty source means the owner entered this listing themselves,
            // which is what decides the scan-in wording.
            source: ($land->source ?? '') === '' ? null : $land->source,
        ));
    }

    /**
     * A request ran out before the owner answered it.
     *
     * Which message depends on whether anybody could have answered. A
     * listing CLAS imported from a provincial dataset has no owner with an
     * account, so "declined by the land owner" would be untrue — those
     * requesters get RequestTimedOut, which says the owner was never
     * reachable and that we are still trying.
     *
     * Everyone else gets the ordinary decision mail with `deleted`, which is
     * the wording the old application used for a timeout and is already a
     * branch in the template. The two applications must read alike while
     * both are sending.
     */
    public function timedOut(object $request, object $land): void
    {
        $requester = $this->person((int) $request->requester_id);

        if (! $this->canSendTo($requester, 'timed-out', $request)) {
            return;
        }

        if (! $this->isImportedListing($land)) {
            $this->decided($request, $land, 'deleted');

            return;
        }

        $this->send($requester->email, new RequestTimedOut(
            requesterName: $requester->name ?? '',
            propertyName: $land->land_name ?? '',
            requestedOn: $request->requested_at
                ? date('M d, Y', (int) $request->requested_at)
                : '',
            windowHours: (int) config('clas.request_expiry_hours'),
        ));
    }

    /**
     * A listing imported from a provincial dataset rather than entered by
     * its owner, and carrying a way to contact whoever does own it.
     *
     * Both halves matter: `source` alone means imported, but without a
     * contact there is nobody for us to keep chasing, so the message about
     * reaching out on their behalf would be empty.
     */
    private function isImportedListing(object $land): bool
    {
        if (($land->source ?? '') === '') {
            return false;
        }

        return ($land->contact_email ?? '') !== '' || ($land->contact_phone ?? '') !== '';
    }

    /**
     * A new request has been made.
     *
     * Auto-approved requests tell the requester, since there is no decision
     * for the owner to make. Everything else tells the owner — but only when
     * the visit is within three days, as before: an owner is not chased about
     * a booking two months out, and they would get one notice per day of a
     * long stay otherwise.
     */
    public function submitted(object $request, object $land, string $dates, bool $autoApproved): void
    {
        if ($autoApproved) {
            $this->decided($request, $land, 'Accepted');

            return;
        }

        if ($this->daysUntil($request->request_date) >= 3) {
            return;
        }

        $owner = $this->person((int) ($land->owner ?? 0));

        if (! $this->canSendTo($owner, 'submitted', $request)) {
            return;
        }

        $requester = $this->person((int) $request->requester_id);

        $this->send($owner->email, new NewRequestForOwner(
            request: $request,
            ownerName: $owner->name ?? '',
            requesterName: $requester->name ?? 'A visitor',
            propertyName: $land->land_name ?? '',
            requestDates: $dates,
        ));
    }

    public function cancelled(object $request, object $land): void
    {
        $requester = $this->person((int) $request->requester_id);
        $owner = $this->person((int) ($land->owner ?? 0));

        if (! $this->canSendTo($owner, 'cancelled', $request)) {
            return;
        }

        $this->send($owner->email, new RequestCancelled(
            request: $request,
            requesterName: $requester->name ?? 'A visitor',
            ownerName: $owner->name ?? '',
            propertyName: $land->land_name ?? '',
            requestDate: $this->formatDate($request->request_date),
        ));
    }

    public function checkedIn(object $request, object $land): void
    {
        $this->movement($request, $land, 'in');
    }

    public function checkedOut(
        object $request,
        object $land,
        ?string $huntingCategory = null,
        ?string $huntingSubCategory = null,
    ): void {
        $this->movement($request, $land, 'out', $huntingCategory, $huntingSubCategory);
    }

    private function movement(
        object $request,
        object $land,
        string $direction,
        ?string $category = null,
        ?string $subCategory = null,
    ): void {
        $requester = $this->person((int) $request->requester_id);
        $owner = $this->person((int) ($land->owner ?? 0));

        if (! $this->canSendTo($owner, 'checked '.$direction, $request)) {
            return;
        }

        $this->send($owner->email, new RequestMovement(
            request: $request,
            requesterName: $requester->name ?? 'A visitor',
            ownerName: $owner->name ?? '',
            propertyName: $land->land_name ?? '',
            movement: $direction,
            huntingCategory: $category,
            huntingSubCategory: $subCategory,
        ));
    }

    /** The user's email and display name, or null when there is no such user. */
    private function person(int $userId): ?object
    {
        if ($userId <= 0) {
            return null;
        }

        return DB::table('user')
            ->leftJoin('profile', 'profile.user_id', '=', 'user.id')
            ->where('user.id', $userId)
            ->select(['user.id', 'user.email', 'profile.name'])
            ->first();
    }

    private function canSendTo(?object $person, string $event, object $request): bool
    {
        if ($person !== null && ! empty($person->email)) {
            return true;
        }

        Log::warning('Booking notification not sent: no address for the recipient.', [
            'event' => $event,
            'request_id' => $request->request_id ?? null,
        ]);

        return false;
    }

    private function send(string $to, object $mailable): void
    {
        Mail::to($to)->send($mailable);
    }

    private function formatDate(?string $date): string
    {
        return $date ? date('M d, Y', strtotime($date)) : '';
    }

    /** Whole days between now and a visit date. */
    private function daysUntil(?string $date): int
    {
        if (! $date) {
            return PHP_INT_MAX;
        }

        return (new \DateTime)->diff(new \DateTime($date))->days;
    }
}
