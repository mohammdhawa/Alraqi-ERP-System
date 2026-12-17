<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What an evaluation's route needs beside its step (evaluation design §9.4, §9.6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            // Counted in the unit they managed: whoever takes the post after
            // them is not over them.
            $table->boolean('as_manager')->default(false)->after('department_id');
            // Its own days to enter it again, when later than its division's.
            $table->date('entry_due_on')->nullable()->after('status_since');
            // Comes to المدير العام after its division's batch, on its own.
            $table->boolean('supplementary')->default(false)->after('entry_due_on');
        });

        DB::table('performance_evaluations')
            ->whereExists(static fn ($unit) => $unit->from('departments')
                ->whereColumn('departments.id', 'performance_evaluations.department_id')
                ->whereColumn('departments.manager_id', 'performance_evaluations.employee_id'))
            ->update(['as_manager' => true]);
    }

    public function down(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->dropColumn(['as_manager', 'entry_due_on', 'supplementary']);
        });
    }
};
