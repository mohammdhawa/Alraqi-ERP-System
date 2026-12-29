<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who submitted each part and when, and what the two make (evaluation design §9.2–§9.4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            // HR's manager's own: the manager's part is all of it (plan G7).
            $table->boolean('whole')->default(false)->after('evaluator_id');
            $table->foreignId('manager_submitted_by')->nullable()->after('status_since')->constrained('employees')->nullOnDelete();
            $table->timestamp('manager_submitted_at')->nullable()->after('manager_submitted_by');
            $table->foreignId('hr_submitted_by')->nullable()->after('manager_submitted_at')->constrained('employees')->nullOnDelete();
            $table->timestamp('hr_submitted_at')->nullable()->after('hr_submitted_by');
            $table->text('training_need')->nullable()->after('hr_submitted_at');
            $table->unsignedTinyInteger('weights_scored')->nullable()->after('training_need');
            $table->decimal('result', 4, 1)->nullable()->after('weights_scored');
            $table->unsignedTinyInteger('band')->nullable()->after('result');   // Band
        });
    }

    public function down(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_submitted_by');
            $table->dropConstrainedForeignId('hr_submitted_by');
            $table->dropColumn(['whole', 'manager_submitted_at', 'hr_submitted_at', 'training_need', 'weights_scored', 'result', 'band']);
        });
    }
};
