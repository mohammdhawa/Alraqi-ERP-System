<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One person's evaluation in one cycle (evaluation design §12), created when
 * entry starts. Where they count, who evaluates them, their template's version
 * and their days are copied here then, so nothing that moves later rewrites a
 * quarter. The scores come with the pieces that enter them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cycle_id')->constrained('performance_cycles');
            $table->foreignId('employee_id')->constrained('employees');
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('division_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('job_title_id')->nullable()->constrained('job_titles')->nullOnDelete();
            $table->foreignId('evaluator_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('template_version_id')->constrained('performance_template_versions');
            $table->unsignedTinyInteger('status');                          // EvaluationStatus
            $table->unsignedTinyInteger('not_issued_reason')->nullable();   // NotIssuedReason
            $table->date('employed_from');
            $table->date('employed_to');
            $table->unsignedSmallInteger('scheduled_days');
            $table->unsignedSmallInteger('leave_days');
            $table->decimal('work_share', 5, 2);
            $table->timestamp('status_since')->nullable();
            $table->timestamps();

            $table->unique(['cycle_id', 'employee_id']);
            $table->index(['cycle_id', 'division_id', 'status'], 'performance_evaluations_division_index');
            $table->index(['evaluator_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_evaluations');
    }
};
