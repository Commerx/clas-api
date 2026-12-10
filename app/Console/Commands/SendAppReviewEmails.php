<?php

namespace App\Console\Commands;

use App\Services\AppReviewEmails;
use Illuminate\Console\Command;

/**
 * Send the thank-you note to people who have just checked out of a visit.
 *
 * Ported from `sendAppReviewEmailToCheckedOutUsers()` in the Yii services
 * cron, which has never delivered one — see App\Services\AppReviewEmails.
 *
 * Safe beside that cron: the claim is a conditional update, so whichever
 * gets there first sends and the other skips.
 */
class SendAppReviewEmails extends Command
{
    protected $signature = 'clas:send-app-review-emails {--dry-run : List who would be mailed and send nothing}';

    protected $description = 'Thank recent visitors and ask them for a review';

    public function handle(AppReviewEmails $reviews): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn(sprintf(
                'Dry run: window is %d days, nothing will be sent.',
                (int) config('clas.app_review.within_days'),
            ));

            foreach ($reviews->due() as $row) {
                $this->line(sprintf(
                    '  request %-7s checked out %s  %s',
                    $row->request_id,
                    $row->checkedout_datetime,
                    $row->land_name,
                ));
            }
        }

        $tally = $reviews->run($dryRun);

        $this->table(
            ['due', 'sent', 'failed', 'queued but too old'],
            [[$tally['due'], $tally['sent'], $tally['failed'], $tally['backlog']]],
        );

        if ($tally['backlog'] > 0) {
            $this->warn(sprintf(
                '%d checkouts are queued but older than the window, so no note is going to them. '
                .'See docs/retiring-the-yii-app.md.',
                $tally['backlog'],
            ));
        }

        return self::SUCCESS;
    }
}
