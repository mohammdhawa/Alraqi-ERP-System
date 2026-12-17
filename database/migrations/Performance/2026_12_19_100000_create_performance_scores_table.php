<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One criterion's score by one party (evaluation design §12): criterion 02
 * has two rows, the manager's and HR's. A draft until its part is submitted;
 * the proposal and the figures behind it are stored then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluation_id')->constrained('performance_evaluations')->cascadeOnDelete();
            $table->unsignedTinyInteger('criterion');             // Criterion
            $table->unsignedTinyInteger('part');                  // EvaluationPart
            $table->unsignedTinyInteger('proposed')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->boolean('not_available')->default(false);
            $table->text('reason')->nullable();
            $table->json('figures')->nullable();
            $table->foreignId('entered_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->unique(['evaluation_id', 'criterion', 'part'], 'performance_scores_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_scores');
    }
};
