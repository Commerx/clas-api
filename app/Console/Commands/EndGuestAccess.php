<?php

namespace App\Console\Commands;

use App\Services\GuestAccess;
use Illuminate\Console\Command;

/**
 * Close the grace period on accounts that never confirmed their email.
 *
 * Ported from `blockLoginForUnverifiedUsers()` in the Yii application's
 * payments cron, which bundles four unrelated jobs into one command. They are
 * separate here so a fault in one cannot stop the others — in the original, an
 * exception while expiring subscriptions would take this with it.
 *
 * Safe to run alongside the Yii cron during the changeover: whichever runs
 * first clears the flag, and the other then finds nothing to do.
 */
class EndGuestAccess extends Command
{
    protected $signature = 'clas:end-guest-access {--dry-run : List who would lose it and change nothing}';

    protected $description = 'End the pre-confirmation grace period where it has run out';

    public function handle(GuestAccess $guests): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('Dry run: nothing will be changed.');

            foreach ($guests->due() as $user) {
                $this->line(sprintf(
                    '  user %-7s window closed %s  %s',
                    $user->id,
                    date('Y-m-d', (int) $user->guest_expiry_at),
                    (int) ($user->confirmed_at ?? 0) > 0
                        ? 'confirmed — flag cleared, session kept'
                        : 'unconfirmed — signed out',
                ));
            }
        }

        $tally = $guests->run($dryRun);

        $this->table(
            ['due', 'ended', 'signed out'],
            [[$tally['due'], $tally['ended'], $tally['signed_out']]],
        );

        return self::SUCCESS;
    }
}
