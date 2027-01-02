<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custody (its design §13): one card for each item, who had it and when, what
 * happened to it, and what was proposed to be deducted for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custody_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('type');                  // ItemType
            $table->string('name', 150);
            $table->string('number', 100)->nullable();            // no spaces, upper case
            $table->decimal('value', 12, 2)->nullable();          // USD
            $table->string('note', 1000)->nullable();             // never shown to whoever has it
            $table->unsignedTinyInteger('state')->default(2);     // ItemState
            $table->string('retire_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['type', 'number']);
            $table->index(['state', 'id']);
        });

        Schema::create('custody_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('custody_items')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('handed_on')->nullable();                // null is «قبل النظام»
            $table->unsignedTinyInteger('condition');             // ItemCondition
            $table->string('defects', 500)->nullable();
            $table->string('extras', 500)->nullable();
            $table->unsignedTinyInteger('status')->default(1);    // HandoverStatus
            $table->timestamp('asked_at')->nullable();            // recorded, or last corrected
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('signature_id')->nullable()->constrained('employee_signatures')->restrictOnDelete();
            $table->unsignedTinyInteger('confirmed_by')->nullable();
            $table->json('signed_text')->nullable();              // as it read when it was signed
            $table->string('objection', 500)->nullable();
            $table->timestamp('objected_at')->nullable();
            $table->date('returned_on')->nullable();
            $table->unsignedTinyInteger('return_condition')->nullable();
            $table->string('return_defects', 500)->nullable();
            $table->string('return_note', 1000)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reminded_3_at')->nullable();
            $table->timestamp('reminded_7_at')->nullable();
            $table->timestamps();

            $table->index(['item_id', 'status']);
            $table->index(['employee_id', 'status']);
            $table->index(['status', 'asked_at']);
        });

        Schema::create('custody_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('handover_id')->constrained('custody_handovers')->restrictOnDelete();
            $table->unsignedTinyInteger('kind');                  // IncidentKind
            $table->date('happened_on');
            $table->string('details', 1000);
            $table->decimal('value', 12, 2);                      // USD
            $table->string('no_deduction_reason', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A row for each proposal, so that a refused one stays.
        Schema::create('custody_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained('custody_incidents')->restrictOnDelete();
            $table->decimal('amount', 12, 2);                     // USD
            $table->unsignedTinyInteger('status')->default(1);    // DeductionStatus
            $table->timestamp('approved_at')->nullable();
            $table->date('taken_on')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('taken_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_deductions');
        Schema::dropIfExists('custody_incidents');
        Schema::dropIfExists('custody_handovers');
        Schema::dropIfExists('custody_items');
    }
};
