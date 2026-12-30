<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employees' contracts, as signed (contracts design §9). When one really ends
 * and where its employee stands are worked out from the rows, never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();

            $table->unsignedTinyInteger('kind');   // ContractKind
            $table->date('starts_on');
            $table->date('ends_on')->nullable();   // null: open
            $table->foreignId('employee_document_id')->nullable()->constrained('employee_documents')->nullOnDelete();
            $table->string('hr_note', 1000)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();

            // The direct manager's opinion on renewing it (design §7).
            $table->unsignedTinyInteger('advice')->nullable();   // RenewalAdvice
            $table->string('advice_note', 1000)->nullable();
            $table->foreignId('advised_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('advised_at')->nullable();

            // The morning's bookkeeping (design §6): each reminder goes once.
            $table->timestamp('hr_60_notified_at')->nullable();
            $table->timestamp('notified_30_at')->nullable();
            $table->timestamp('ended_notified_at')->nullable();

            $table->string('removal_reason', 1000)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'starts_on']);
            $table->index('ends_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_contracts');
    }
};
