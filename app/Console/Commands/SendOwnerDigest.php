<?php

namespace App\Console\Commands;

use App\Services\OwnerDigest;
use Illuminate\Console\Command;

/**
 * Tell land owners what is waiting for them.
 *
 * Ported from `sendRequestNotifications()` in the Yii requests cron.
 * **Inert until `OWNER_DIGEST_ENABLED` is set**: it reports state rather than
 * acting on it, so running it beside that cron gives every owner two digests
 * a day.
 */
class SendOwnerDigest extends Command
{
    protected $signature = 'clas:send-owner-digest {--dry-run : List who would be mailed and send nothing}';

    protected $description = 'Mail land owners their pending requests and upcoming bookings';

    public function handle(OwnerDigest $digest): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! config('clas.owner_digest.enabled')) {
            $this->warn(
                'Switched off: OWNER_DIGEST_ENABLED is not set. '
                .'Leave it off until the Yii requests cron stops, or owners get two digests a day.'
            );

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Dry run: nothing will be sent.');

            foreach ($digest->due() as $owner) {
                $this->line(sprintf(
                    '  owner %-7s %d pending, %d upcoming',
                    $owner->id,
                    count($owner->requests),
                    count($owner->bookings),
                ));
            }
        }

        $tally = $digest->run($dryRun);

        $this->table(['due', 'sent', 'failed'], [[$tally['due'], $tally['sent'], $tally['failed']]]);

        if (config('clas.owner_digest.action_url_base') === null) {
            $this->line('Accept/Decline buttons are omitted: no OWNER_DIGEST_ACTION_URL configured.');
        }

        return self::SUCCESS;
    }
}
