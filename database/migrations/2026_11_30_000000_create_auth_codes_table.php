<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Short codes for password reset and email confirmation, typed into the app.
 *
 * Why not the shared `token` table. That table is dektrium's, the old web
 * application still serves the pages that consume it, and it is matched on
 * (user_id, code) with no attempt limit. A code short enough to type would
 * therefore also be accepted by that application's reset page — turning a
 * six-digit code into a brute-forceable password reset on an application we
 * have agreed not to change. Keeping these codes here means the old
 * application cannot see them, so its behaviour sets no limit on ours.
 *
 * On `clas_api` for the same reason as `stripe_events` and
 * `subscription_reminders`: this is this application's own bookkeeping.
 *
 * The code itself is never stored. `code_hash` is an HMAC of it keyed by the
 * application key — not bcrypt. Bcrypt is the right choice for a password,
 * where the input is unknown; here the input space is a million six-digit
 * strings, so anyone holding the table could hash all of them. An HMAC cannot
 * be attacked that way without the application key, which is not in the
 * database.
 */
return new class extends Migration
{
    protected $connection = 'clas_api';

    public function up(): void
    {
        Schema::connection($this->connection)->create('auth_codes', function (Blueprint $table) {
            $table->id();

            // `user.id` in the shared database. No foreign key: different
            // connection, and a stale code is harmless once expired.
            $table->unsignedBigInteger('user_id');

            // 'password_reset' or 'email_confirmation'.
            $table->string('purpose', 32);

            /*
             * One live code per purpose per user, enforced here rather than
             * remembered in code.
             *
             * Without it, every code ever issued stays valid until it
             * expires, so one leaked message from this morning is still a
             * working password reset this afternoon. The old `token` table
             * has no such key and both applications have to delete by hand
             * to make a reset single-use; this makes issuing a new code
             * structurally replace the old one.
             */
            $table->unique(['user_id', 'purpose'], 'one_live_code_per_purpose');

            $table->string('code_hash', 64);

            $table->timestamp('expires_at');

            /*
             * Wrong guesses so far. A six-digit code is only safe with a cap:
             * five attempts turns a one-in-a-million guess into five chances,
             * where an uncapped code is a million chances for anyone willing
             * to wait.
             */
            $table->unsignedTinyInteger('attempts')->default(0);

            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('auth_codes');
    }
};
