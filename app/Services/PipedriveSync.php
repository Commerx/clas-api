<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pushing accounts into the CRM, which the Yii requests cron does today.
 *
 * Ported from `syncToPipedrive()` in `commands/RequestsController.php`. An
 * account with no `profile.pipedrive_person_id` is created in Pipedrive and
 * the returned id written back, so each one goes once.
 *
 * **The payload is rebuilt for v2, not copied.** The old one is a v1 body,
 * and v2 changed the shape underneath it: `email` and `phone` became
 * `emails` and `phones`, `label` became `label_ids`, custom fields moved
 * from the root into `custom_fields`, and a monetary field became an object
 * with its currency rather than a value plus a `_currency` sibling. Posting
 * the v1 body to v2 would be accepted in parts and silently drop the rest —
 * the person would arrive with no address, no membership status and no
 * subscription.
 *
 * The id is written back **only after Pipedrive confirms the person**. The
 * other order would mark an account synced that does not exist in the CRM,
 * and nothing would ever retry it.
 */
class PipedriveSync
{
    public function __construct(private PipedriveClient $client) {}

    /**
     * Accounts not yet in the CRM.
     *
     * @return array<int, object>
     */
    public function due(): array
    {
        if (! $this->client->isConfigured()) {
            return [];
        }

        return DB::table('user as u')
            ->join('profile as p', 'p.user_id', '=', 'u.id')
            ->where(function ($unsynced) {
                $unsynced->whereNull('p.pipedrive_person_id')
                    ->orWhere('p.pipedrive_person_id', 0);
            })
            // Somebody with no address is not a contact worth creating, and
            // the old cron's inner join on profile excluded them anyway.
            ->whereNotNull('u.email')
            ->where('u.email', '<>', '')
            ->orderBy('u.id')
            ->limit(max(1, (int) config('services.pipedrive.batch', 100)))
            ->get([
                'u.id', 'u.username', 'u.email',
                'p.name', 'p.first_name', 'p.last_name', 'p.phone', 'p.occupation',
                'p.street', 'p.city', 'p.province', 'p.postal_code', 'p.country',
            ])
            ->all();
    }

    /**
     * Push them.
     *
     * @return array{due:int, created:int, noted:int, failed:int}
     */
    public function run(bool $dryRun = false): array
    {
        $due = $this->due();
        $created = $noted = $failed = 0;

        foreach ($due as $user) {
            if ($dryRun) {
                continue;
            }

            $personId = $this->client->createPerson($this->person($user));

            if ($personId === null) {
                $failed++;

                continue;
            }

            DB::table('profile')
                ->where('user_id', $user->id)
                ->update(['pipedrive_person_id' => $personId]);

            $created++;

            $note = $this->note($user);

            if ($note !== null && $this->client->createNote($personId, $note)) {
                $noted++;
            }
        }

        return ['due' => count($due), 'created' => $created, 'noted' => $noted, 'failed' => $failed];
    }

    /**
     * The v2 person body.
     *
     * @return array<string, mixed>
     */
    public function person(object $user): array
    {
        $fields = (array) config('services.pipedrive.fields');
        $options = (array) config('services.pipedrive.options');

        $owns = DB::table('land')->where('owner', $user->id)->exists();
        $subscription = DB::table('user_subscription')
            ->where('user_id', $user->id)
            ->orderByDesc('subscription_id')
            ->first();

        $contactType = [$options['contact_type_member']];
        $memberStatus = [];

        if ($owns) {
            $contactType[] = $options['contact_type_landowner'];
            $memberStatus[] = $options['status_landowner'];
        } else {
            $memberStatus[] = $options['status_user'];
        }

        if ($subscription === null) {
            $memberStatus[] = $options['status_incomplete'];
            $label = $options['label_incomplete'];
        } elseif ($subscription->status !== 'Active') {
            $memberStatus[] = $options['status_expired'];
            $label = $options['label_expired'];
        } else {
            $label = $options['label_active'];
        }

        $custom = [
            $fields['username'] => (string) $user->username,
            // Multiple-option fields are arrays of numbers in v2, where v1
            // took a comma-joined string.
            $fields['contact_type'] => array_values($contactType),
            $fields['member_status'] => array_values($memberStatus),
        ];

        $address = trim(implode(' ', array_filter([
            $user->street, $user->city, $user->province, $user->postal_code, $user->country,
        ])));

        if ($address !== '') {
            $custom[$fields['address']] = $address;
        }

        if (($user->occupation ?? '') !== '') {
            $custom[$fields['occupation']] = (string) $user->occupation;
        }

        if ($subscription !== null) {
            $custom[$fields['subscription_start']] = (string) $subscription->start_date;
            $custom[$fields['subscription_expiry']] = (string) $subscription->expiration_date;
            // Monetary fields are one object in v2, not a value and a
            // separate `_currency` key.
            $custom[$fields['subscription_amount']] = [
                'value' => (float) $subscription->subscription_amount,
                'currency' => strtoupper((string) config('services.stripe.currency', 'cad')),
            ];
        }

        $person = [
            'name' => (string) ($user->name ?: trim($user->first_name.' '.$user->last_name)),
            'first_name' => (string) $user->first_name,
            'last_name' => (string) $user->last_name,
            // `emails`, not `email`, and `label_ids`, not `label`.
            'emails' => [['value' => (string) $user->email, 'label' => 'work', 'primary' => true]],
            'label_ids' => [$label],
            'marketing_status' => 'subscribed',
            'custom_fields' => $custom,
        ];

        if (($user->phone ?? '') !== '') {
            $person['phones'] = [['value' => (string) $user->phone, 'primary' => true]];
        }

        return $person;
    }

    /**
     * The subscription history note, or null when there is none.
     *
     * Still v1: Pipedrive has no v2 Notes endpoint.
     */
    private function note(object $user): ?string
    {
        $rows = DB::table('user_subscription as us')
            ->leftJoin('subscription_transactions as t', 't.subscription_id', '=', 'us.subscription_id')
            ->where('us.user_id', $user->id)
            ->orderByDesc('us.subscription_id')
            ->get([
                'us.subscription_id', 'us.status', 'us.start_date', 'us.expiration_date',
                't.order_id', 't.txn_number', 't.amount',
            ]);

        if ($rows->isEmpty()) {
            return null;
        }

        $lines = ['<p><strong>CLAS subscription history</strong></p><table><tbody>'];

        foreach ($rows as $row) {
            $lines[] = sprintf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                e((string) $row->status),
                e((string) $row->start_date),
                e((string) $row->expiration_date),
                e((string) ($row->order_id ?? '')),
                e((string) ($row->amount ?? '')),
            );
        }

        $lines[] = '</tbody></table>';

        return implode('', $lines);
    }
}
