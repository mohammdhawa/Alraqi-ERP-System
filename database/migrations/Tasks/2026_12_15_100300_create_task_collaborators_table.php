<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * task_collaborators — employees from any unit who follow a task and comment on it; never counted (tasks design §5.4, T6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_collaborators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks');
            $table->foreignId('employee_id')->constrained('employees');
            $table->foreignId('added_by')->constrained('employees');
            $table->timestamps();

            $table->unique(['task_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_collaborators');
    }
};
