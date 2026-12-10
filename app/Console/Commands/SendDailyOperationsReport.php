<?php

namespace App\Console\Commands;

use App\Mail\DailyOperationsReport as DailyOperationsReportMail;
use App\Services\DailyOperationsReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Mail the overnight job figures to whoever watches them.
 *
 * Replaces the mail at the end of the Yii payments cron. Separate from the
 * jobs it reports on, deliberately: that one is the last statement in an
 * action that also takes money, so a failure anywhere earlier means no
 * report — exactly when a report would be most useful.
 */
class SendDailyOperationsReport extends Command
{
    protected $signature = 'clas:send-ops-report
        {--date= : The day to report on, Y-m-d. Defaults to today}
        {--dry-run : Print the figures and send nothing}';

    protected $description = 'Mail a summary of what the overnight jobs did';

    public function handle(DailyOperationsReport $reports): int
    {
        $report = $reports->forDay($this->option('date'));
        $to = (array) config('clas.ops_report_emails');

        $this->table(
            ['figure', 'value'],
            [
                ['date', $report['date']],
                ['renewals attempted', $report['renewals']['attempted']],
                ['renewals approved', $report['renewals']['approved']],
                ['renewals declined', $report['renewals']['declined']],
                ['taken', '$'.$report['renewals']['taken']],
                ['subscriptions expired', $report['expiries']],
                ['renewal reminders', $report['renewal_reminders']],
                ['confirmation reminders', $report['confirmation_reminders']],
                ['stripe events', $report['stripe_events']],
            ],
        );

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing sent.');

            return self::SUCCESS;
        }

        if ($to === []) {
            $this->warn(
                'Nobody is configured to receive this: set OPS_REPORT_EMAILS. '
                .'Nothing sent.'
            );

            return self::SUCCESS;
        }

        Mail::to($to)->send(new DailyOperationsReportMail($report));

        $this->info('Sent to '.implode(', ', $to).'.');

        return self::SUCCESS;
    }
}
