<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What managers wrote of an employee during a quarter (evaluation design
 * §11.1). Written once: `created_at` only. A note belongs to the quarter of
 * its date, with or without a cycle. Its files are attachments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees');
            $table->foreignId('author_id')->constrained('employees');
            $table->text('body');
            $table->date('noted_on');
            $table->timestamp('created_at')->nullable();

            $table->index(['employee_id', 'noted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_notes');
    }
};
