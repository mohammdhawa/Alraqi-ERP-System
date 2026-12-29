<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a result under 50 opens, and the tasks put in it (evaluation design §11.4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_improvement_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluation_id')->unique()->constrained('performance_evaluations')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('opened_on');
            $table->date('ends_on');
            $table->unsignedTinyInteger('status');   // PlanStatus
            $table->timestamps();
            $table->index(['status', 'ends_on']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('improvement_plan_id')->nullable()->constrained('performance_improvement_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $table) => $table->dropConstrainedForeignId('improvement_plan_id'));
        Schema::dropIfExists('performance_improvement_plans');
    }
};
