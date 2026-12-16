<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More time for entry, for one division or for all (null), with the reason
 * (evaluation design §9.5). Rows are added, never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_cycle_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cycle_id')->constrained('performance_cycles');
            $table->foreignId('division_id')->nullable()->constrained('departments')->cascadeOnDelete();
            $table->date('due_on');
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_cycle_extensions');
    }
};
