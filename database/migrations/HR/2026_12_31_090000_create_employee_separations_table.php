<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ending of employees' services (end-of-service design §12). A closed row
 * is a finished period of work; the present one is on the employee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_separations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();

            $table->unsignedTinyInteger('reason');              // SeparationReason
            $table->string('company', 150)->nullable();         // a transfer's
            $table->string('explanation', 500)->nullable();     // «أخرى»
            $table->date('starts_on')->nullable();              // the period's first day, written at closing
            $table->date('last_day');
            $table->string('note', 1000)->nullable();
            $table->unsignedTinyInteger('status');              // SeparationStatus

            // The unit they manage and what becomes of it (design §5).
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('next_manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->boolean('leave_vacant')->nullable();

            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('handover')->nullable();               // what was still open, at closing (§7)

            // The reminders' bookkeeping (design §8): each goes once.
            $table->timestamp('notified_7_at')->nullable();
            $table->timestamp('notified_1_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamp('failed_notified_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'last_day']);
            $table->index(['status', 'last_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_separations');
    }
};
