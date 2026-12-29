<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Papers employees send from the app, until HR decides (employee file design
 * §3, §5). A waiting or rejected paper is only ever here: accepting one
 * creates its `employee_documents` row, over the same file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_paper_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();

            $table->unsignedTinyInteger('type');   // EmployeeDocumentType
            $table->string('title')->nullable();
            $table->string('issuer')->nullable();
            $table->date('issued_at')->nullable();
            $table->date('expires_at')->nullable();

            $table->string('file_path')->nullable();   // null once the file is deleted
            $table->string('original_name')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unsignedTinyInteger('status')->default(1);   // PaperUploadStatus
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('rejection_reason', 1000)->nullable();
            $table->foreignId('employee_document_id')->nullable()->constrained('employee_documents')->nullOnDelete();

            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_paper_uploads');
    }
};
