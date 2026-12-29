<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tasks — a piece of work a manager gives one employee, with a due date (tasks design §5.1). `due_date` moves only by an approved extension; `original_due_date` never moves. `series_id` comes with recurring tasks (piece 3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('priority')->default(2);
            $table->unsignedTinyInteger('status')->default(1);
            $table->foreignId('assigned_by')->constrained('employees');
            $table->foreignId('assignee_id')->constrained('employees');
            $table->foreignId('department_id')->nullable()->constrained('departments');
            $table->date('due_date');
            $table->date('original_due_date');
            $table->boolean('requires_attachment')->default(false);
            $table->timestamp('seen_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->date('done_on')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['assignee_id', 'due_date']);
            $table->index(['department_id', 'status']);
            $table->index(['assigned_by', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
