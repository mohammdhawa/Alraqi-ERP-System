<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index notifications the way they are read: one user's, always.
 *
 *   (user_id, is_read)     the unread badge, polled every minute by each open
 *                          dashboard tab, and mark-all-read.
 *   (user_id, created_at)  the list, newest first. InnoDB appends the primary
 *                          key, so the `id` tie-break comes with it.
 *
 * With `user_id` and `is_read` indexed apart, the server intersected the two:
 * every poll read the unread rows of the WHOLE company to count one person's.
 *
 * `is_read` ALONE IS DROPPED: nothing asks for it without a user.
 *
 * ⚙️ `user_id`'s OWN INDEX GOES ONLY IF IT IS STILL THERE. MySQL made it for
 * the foreign key and removes it by itself once another index begins with the
 * column, so dropping it outright fails with error 1091. The one `down()` puts
 * back — the key needs an index before these two can go — is an ordinary index
 * that MySQL keeps, and a second `up()` has to drop it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['user_id', 'is_read']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['is_read']);
        });

        if (Schema::hasIndex('notifications', 'notifications_user_id_foreign')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex('notifications_user_id_foreign');
            });
        }
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->index('user_id', 'notifications_user_id_foreign');
            $table->index('is_read');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'is_read']);
            $table->dropIndex(['user_id', 'created_at']);
        });
    }
};
