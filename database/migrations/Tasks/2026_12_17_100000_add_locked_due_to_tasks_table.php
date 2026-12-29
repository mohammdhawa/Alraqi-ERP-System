<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the evaluation's lock keeps of a task (tasks design §9.3; plan F2):
 *
 * - `locked_due`, the date it was counted by. Leave or a holiday added later
 *   never moves it out of an approved period.
 * - `locked_outcome`, its result then (`TaskOutcome`: on_time, late or
 *   not_done). Stored, not re-derived from `done_at` and `locked_at`: an
 *   accept waiting on the lock's row lock may stamp the same second.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->date('locked_due')->nullable()->after('locked_at');
            $table->string('locked_outcome', 20)->nullable()->after('locked_due');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['locked_due', 'locked_outcome']);
        });
    }
};
