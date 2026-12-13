<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * task_extensions — the assignee asks for a later due date; the reviewer decides (tasks design §5.3, T10). At most one pending per task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks');
            $table->foreignId('requested_by')->constrained('employees');
            $table->date('from_due_date');
            $table->date('requested_due_date');
            $table->text('reason');
            $table->unsignedTinyInteger('status')->default(1);
            $table->foreignId('decided_by')->nullable()->constrained('employees');
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->index('task_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_extensions');
    }
};
