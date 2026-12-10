<?php

namespace App\Console\Commands;

use App\Services\RequestExpiry;
use Illuminate\Console\Command;

/**
 * Close booking requests the land owner never answered.
 *
 * Replaces two Yii jobs that did the same thing at different thresholds. It
 * finds nothing while the old cron still runs — that one fires at 24 hours,
 * so no request survives to the 36 this uses — which is what makes it safe to
 * schedule during the overlap.
 */
class ExpireRequests extends Command
{
    protected $signature = 'clas:expire-requests {--dry-run : List what would expire and change nothing}';

    protected $description = 'Expire booking requests left unanswered past the window';

    public function handle(RequestExpiry $requests): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $hours = (int) config('clas.request_expiry_hours');

        if ($dryRun) {
            $this->warn(sprintf('Dry run: window is %d hours, nothing will change.', $hours));

            foreach ($requests->due() as $row) {
                $this->line(sprintf(
                    '  request %-7s land %-7s asked %s  %s',
                    $row->request_id,
                    $row->land_id,
                    date('Y-m-d H:i', (int) $row->requested_at),
                    ($row->source ?? '') === '' ? 'owner-managed' : 'imported listing',
                ));
            }
        }

        $tally = $requests->run($dryRun);

        $this->table(
            ['due', 'expired', 'notified', 'failed'],
            [[$tally['due'], $tally['expired'], $tally['notified'], $tally['failed']]],
        );

        return self::SUCCESS;
    }
}
