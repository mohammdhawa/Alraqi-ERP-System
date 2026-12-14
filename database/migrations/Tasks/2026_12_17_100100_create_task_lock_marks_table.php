<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * task_lock_marks — for each employee, the last date the evaluation locked
 * their tasks through (tasks design §9.3; plan F5). An approved period is
 * closed: a task whose effective due date later falls on or before the mark
 * (a holiday or an excuse removed) counts the day after it, in the next open
 * period — never in an approved one, and never nowhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_lock_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained('employees');
            $table->date('locked_through');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_lock_marks');
    }
};
