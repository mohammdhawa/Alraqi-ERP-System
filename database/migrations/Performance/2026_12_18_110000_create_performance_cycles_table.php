<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One calendar quarter's evaluation, for the whole company (no units chosen)
 * or for chosen units, each with its subtree: the pilot (evaluation design §7,
 * §11.9). One per quarter. No soft deletes: only a cycle nothing was entered
 * in can be deleted, and its quarter may then be opened again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_cycles', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('quarter');
            $table->date('starts_on')->unique();
            $table->date('ends_on');
            $table->unsignedTinyInteger('status')->default(1);   // CycleStatus
            $table->timestamp('entry_started_at')->nullable();
            $table->date('entry_due_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('performance_cycle_units', function (Blueprint $table) {
            $table->foreignId('cycle_id')->constrained('performance_cycles')->cascadeOnDelete();
            $table->foreignId('department_id')->constrained('departments')->cascadeOnDelete();
            $table->primary(['cycle_id', 'department_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_cycle_units');
        Schema::dropIfExists('performance_cycles');
    }
};
