<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The company's thresholds and minimums by quarter (evaluation design §6.2).
 * Kept whole as JSON: they are always read together, through
 * PerformanceRules, and never searched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->date('effective_from')->unique();
            $table->json('rules');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_rule_versions');
    }
};
