<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An employee asks that their result be looked at again, once (evaluation design §11.3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_review_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluation_id')->unique()->constrained('performance_evaluations')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('performance_evaluation_versions')->cascadeOnDelete();
            $table->text('reason');
            $table->unsignedTinyInteger('state');   // ReviewState
            $table->boolean('changed')->nullable();
            $table->text('decision_reason')->nullable();
            $table->json('decided_scores')->nullable();
            $table->decimal('decided_result', 4, 1)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('sent_back_note')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_review_requests');
    }
};
