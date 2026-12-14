<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tasks.series_id — the series an occurrence came from (tasks design §5.1,
 * §8), with one occurrence per series and first due date: a second run of the
 * generator cannot make it twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('series_id')->nullable()->after('requires_attachment')->constrained('task_series')->nullOnDelete();
            $table->unique(['series_id', 'original_due_date']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // The foreign key first: on MySQL it may be using the unique index.
            $table->dropForeign(['series_id']);
            $table->dropUnique(['series_id', 'original_due_date']);
            $table->dropColumn('series_id');
        });
    }
};
