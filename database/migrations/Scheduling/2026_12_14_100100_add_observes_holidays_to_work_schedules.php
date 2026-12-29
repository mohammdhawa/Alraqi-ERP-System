<?php

declare(strict_types=1);

use App\Modules\Scheduling\Enums\WorkScheduleKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * work_schedules.observes_holidays — whether the schedule's people stop on an
 * official holiday (tasks design §10). Set by kind: a weekly schedule (the
 * office) observes them, a cycle (the guards) keeps running. HR may change it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_schedules', function (Blueprint $table) {
            $table->boolean('observes_holidays')->default(false)->after('is_active');
        });

        $this->setByKind();
    }

    public function setByKind(): void
    {
        DB::table('work_schedules')->update([
            'observes_holidays' => DB::raw('CASE WHEN kind = '.WorkScheduleKind::Weekly->value.' THEN 1 ELSE 0 END'),
        ]);
    }

    public function down(): void
    {
        Schema::table('work_schedules', function (Blueprint $table) {
            $table->dropColumn('observes_holidays');
        });
    }
};
