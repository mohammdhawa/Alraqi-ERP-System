<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index "what did this person do" — the audit trail's `user_id` filter.
 *
 * 2026_09_20_100000 left `user_id` with its foreign key's index, as "selective
 * enough that the trailing ORDER BY created_at sorts a handful of rows". That
 * holds for a quiet account, not for a busy one: a year of one person's
 * requests is a hundred thousand rows and more.
 *
 *   (user_id, created_at)  the page, newest first. Without it MySQL walks
 *                          everyone's rows backwards until it has met fifteen
 *                          of this person's — two seconds for an account that
 *                          stopped six months ago, the one an audit asks about.
 *   (user_id, event)       the total, under the event groups the dashboard
 *                          always sends. Without it each of the person's rows
 *                          is read to learn its event.
 *
 * BOTH WERE MEASURED (3M rows, MariaDB 10.4), and one wider index does not do
 * the work of the two: with `event` after `created_at` the page no longer
 * comes out in order, and with it before, the same when no event is asked for.
 *
 * COST: one more index written per row than before — the two replace the
 * foreign key's own (2026_12_10_110000_index_notifications_by_user says why
 * that one is dropped only if it is still there).
 *
 * ⚠️ On a large table, run this at a quiet hour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'event']);
        });

        if (Schema::hasIndex('audit_logs', 'audit_logs_user_id_foreign')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropIndex('audit_logs_user_id_foreign');
            });
        }
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index('user_id', 'audit_logs_user_id_foreign');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropIndex(['user_id', 'event']);
        });
    }
};
