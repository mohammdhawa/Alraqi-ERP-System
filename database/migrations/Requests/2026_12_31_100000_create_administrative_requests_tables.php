<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Administrative requests and their types (their design §11). The certificate
 * and the resignation come with what they do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('administrative_request_types', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->nullable()->unique();   // RequestKind; null for one HR added
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->json('route');                             // "manager", "hr", {"unit": id}, in order
            $table->unsignedTinyInteger('attachment');         // AttachmentRule
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('administrative_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('type_id')->constrained('administrative_request_types')->restrictOnDelete();
            $table->string('type_name', 100);                  // as it was called when this was sent
            $table->json('details')->nullable();
            $table->string('text', 2000)->nullable();
            $table->unsignedTinyInteger('status')->default(1); // RequestStatus
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
            $table->index(['status', 'id']);
        });

        $now = now();
        DB::table('administrative_request_types')->insert(array_map(
            static fn (array $type): array => [...$type, 'attachment' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            [
                ['key' => 'data_change', 'name' => 'تعديل بيانات', 'route' => '["hr"]'],
                ['key' => 'general', 'name' => 'طلب عام', 'route' => '["manager","hr"]'],
            ],
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('administrative_requests');
        Schema::dropIfExists('administrative_request_types');
    }
};
