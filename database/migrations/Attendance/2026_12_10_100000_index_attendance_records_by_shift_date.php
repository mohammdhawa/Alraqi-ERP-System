<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index the date every company-wide attendance read asks for.
 *
 * `(employee_id, shift_date)` serves one person's days. The records list
 * (today by default) and the shift clock, every five minutes, ask for a date
 * across everyone, and no index began with it, so each read the whole table.
 *
 * It works only with the range in AttendanceRecord::scopeInDateRange(): a
 * column wrapped in DATE() cannot use an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->index('shift_date');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex(['shift_date']);
        });
    }
};
