<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per confirmation reminder sent, so nobody is nudged twice.
 *
 * The Yii version keeps no record. It matches on the exact age of the
 * account — `daysDifference == 2 || == 4 || == 6` — which fails in both
 * directions: a day the cron does not run is a cohort that never hears
 * anything, and running it twice in a day sends twice.
 *
 * The same fault, and the same fix, as `subscription_reminders`. A row is
 * claimed under a unique key before the mail goes out, so the claim is a
 * promise that somebody is sending it rather than a record that somebody did.
 *
 * On `clas_api` rather than the shared database: the Yii application has no
 * interest in it, and two applications sharing a schema is already enough.
 */
return new class extends Migration
{
    protected $connection = 'clas_api';

    public function up(): void
    {
        Schema::connection($this->connection)->create('confirmation_reminders', function (Blueprint $table) {
            $table->id();

            // `user.id` in the shared database. No foreign key: different
            // connection, and a reminder outliving its account is harmless.
            $table->unsignedBigInteger('user_id');

            /*
             * Which nudge this is — the account's age in days when it was
             * due, from `clas.confirmation_reminders.days`.
             *
             * Storing the stage rather than just the user is what lets three
             * reminders happen without a counter, and what lets a stage be
             * marked as passed without sending: an account that goes quiet
             * for a week should get one message, not the three it missed.
             */
            $table->unsignedTinyInteger('day');

            $table->unique(['user_id', 'day'], 'one_reminder_per_stage');

            /*
             * False when the stage was recorded only to stop it firing later
             * — the catch-up case, where an older stage is skipped because a
             * newer one is being sent instead.
             */
            $table->boolean('mailed')->default(true);

            $table->timestamp('sent_at');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('confirmation_reminders');
    }
};
