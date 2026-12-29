<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * task_series — a weekly or monthly task, set up once; each occurrence is an
 * ordinary task made ahead of its due date (tasks design §5.7, §8). Stopped,
 * never deleted. `stop_reason` is set when the series stopped itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_series', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('priority')->default(2);
            $table->boolean('requires_attachment')->default(false);
            $table->foreignId('assigned_by')->constrained('employees');
            $table->foreignId('assignee_id')->constrained('employees');
            $table->foreignId('department_id')->nullable()->constrained('departments');
            $table->json('collaborator_ids');
            $table->unsignedTinyInteger('frequency');
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('last_generated_due')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->foreignId('stopped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stop_reason', 40)->nullable();
            $table->timestamps();

            $table->index(['assigned_by', 'stopped_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_series');
    }
};
