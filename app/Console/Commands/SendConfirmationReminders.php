<?php

namespace App\Console\Commands;

use App\Services\ConfirmationReminders;
use Illuminate\Console\Command;

/**
 * Nudge accounts that signed up and never confirmed their email.
 *
 * Ported from `sendEmailConfirmationReminder()` in the Yii payments cron.
 * **Inert until `CONFIRMATION_REMINDERS_ENABLED` is set**, because this is
 * the one ported job that cannot run beside its counterpart: that cron sends
 * the same nudge and knows nothing about what this one has recorded.
 */
class SendConfirmationReminders extends Command
{
    protected $signature = 'clas:send-confirmation-reminders {--dry-run : List who would be nudged and send nothing}';

    protected $description = 'Remind unconfirmed accounts before their grace period ends';

    public function handle(ConfirmationReminders $reminders): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! config('clas.confirmation_reminders.enabled')) {
            $this->warn(
                'Switched off: CONFIRMATION_REMINDERS_ENABLED is not set. '
                .'Leave it off until the Yii payments cron stops, or every account gets two nudges.'
            );

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Dry run: nothing will be sent or recorded.');

            foreach ($reminders->due() as $user) {
                $this->line(sprintf(
                    '  user %-7s day %-2s  access ends %s%s',
                    $user->id,
                    $user->stage,
                    date('Y-m-d', (int) $user->guest_expiry_at),
                    $user->supersedes === []
                        ? ''
                        : '  (also passing '.implode(', ', $user->supersedes).')',
                ));
            }
        }

        $tally = $reminders->run($dryRun);

        $this->table(
            ['due', 'sent', 'stages passed', 'failed'],
            [[$tally['due'], $tally['sent'], $tally['superseded'], $tally['failed']]],
        );

        return self::SUCCESS;
    }
}
