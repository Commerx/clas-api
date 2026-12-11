<?php

namespace App\Console\Commands;

use App\Services\PipedriveClient;
use App\Services\PipedriveSync;
use Illuminate\Console\Command;

/**
 * Push accounts that are not yet in the CRM.
 *
 * Ported from `syncToPipedrive()` in the Yii requests cron. Inert until
 * `PIPEDRIVE_API_TOKEN` is set, so no deployment starts writing to a shared
 * CRM by accident — and the old integration's token is hardcoded in that
 * repository, so it should be rotated before this takes over rather than
 * copied across.
 */
class SyncPipedrive extends Command
{
    protected $signature = 'clas:sync-pipedrive {--dry-run : List who would be pushed and write nothing}';

    protected $description = 'Create Pipedrive contacts for accounts that have none';

    public function handle(PipedriveSync $sync, PipedriveClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->warn('Switched off: PIPEDRIVE_API_TOKEN is not set. Nothing was pushed.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('Dry run: nothing will be sent or written back.');

            foreach ($sync->due() as $user) {
                $this->line(sprintf('  user %-7s %s', $user->id, $user->email));
            }
        }

        $tally = $sync->run($dryRun);

        $this->table(
            ['due', 'created', 'noted', 'failed'],
            [[$tally['due'], $tally['created'], $tally['noted'], $tally['failed']]],
        );

        return self::SUCCESS;
    }
}
