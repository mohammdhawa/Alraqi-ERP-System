<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every approved result, kept whole (evaluation design §11.6). Its result never changes; only the employee's «اطّلعت», and a withdrawal, are added. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_evaluation_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluation_id')->constrained('performance_evaluations')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->unsignedTinyInteger('origin');   // VersionOrigin
            $table->unsignedTinyInteger('weights_scored');
            $table->decimal('result', 4, 1);
            $table->unsignedTinyInteger('band');     // Band
            $table->json('snapshot');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->useCurrent();   // named, or an older server adds ON UPDATE to it
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();   // المدير العام closed it as not issued since
            $table->unique(['evaluation_id', 'number'], 'performance_versions_number_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_evaluation_versions');
    }
};
