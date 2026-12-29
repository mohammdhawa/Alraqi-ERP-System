<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluation templates (evaluation design §6.1): who a set of weights is for,
 * and the weights by quarter. A job title is in at most one template; one that
 * is in none takes the default. `effective_from` is a quarter's first day
 * (plan F3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('performance_template_job_titles', function (Blueprint $table) {
            $table->foreignId('template_id')->constrained('performance_templates')->cascadeOnDelete();
            $table->foreignId('job_title_id')->primary()->constrained('job_titles')->cascadeOnDelete();
        });

        Schema::create('performance_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('performance_templates')->cascadeOnDelete();
            $table->date('effective_from');
            foreach (range(1, 8) as $criterion) {
                $table->unsignedTinyInteger("weight_{$criterion}");
            }
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['template_id', 'effective_from'], 'performance_template_versions_from_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_template_versions');
        Schema::dropIfExists('performance_template_job_titles');
        Schema::dropIfExists('performance_templates');
    }
};
