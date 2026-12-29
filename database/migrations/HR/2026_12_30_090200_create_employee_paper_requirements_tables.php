<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The papers HR requires (employee file design §6): of everyone, or of the
 * holders of some job titles. Empty at first, so nothing is missing for anyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_paper_requirements', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('type')->unique();   // EmployeeDocumentType
            $table->boolean('for_everyone');
            $table->timestamps();
        });

        // Its keys are named by hand: the generated names pass MySQL's 64.
        Schema::create('employee_paper_requirement_job_title', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requirement_id');
            $table->foreignId('job_title_id');

            $table->foreign('requirement_id', 'paper_requirement_title_requirement_fk')
                ->references('id')->on('employee_paper_requirements')->cascadeOnDelete();
            $table->foreign('job_title_id', 'paper_requirement_title_job_title_fk')
                ->references('id')->on('job_titles')->cascadeOnDelete();
            $table->unique(['requirement_id', 'job_title_id'], 'paper_requirement_title_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_paper_requirement_job_title');
        Schema::dropIfExists('employee_paper_requirements');
    }
};
