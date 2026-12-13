<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * task_submissions — one row per hand-in (tasks design §5.2). Null `outcome` is pending; at most one pending per task, held by the service under a row lock. Files attach here (morph `task_submission`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks');
            $table->foreignId('submitted_by')->constrained('employees');
            $table->text('note')->nullable();
            $table->timestamp('submitted_at');
            $table->date('submitted_on');
            $table->unsignedTinyInteger('outcome')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('employees');
            $table->timestamp('decided_at')->nullable();
            $table->text('return_reason')->nullable();
            $table->timestamps();

            $table->index('task_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_submissions');
    }
};
