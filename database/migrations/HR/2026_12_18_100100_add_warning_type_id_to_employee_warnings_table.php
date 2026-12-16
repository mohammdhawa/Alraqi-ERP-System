<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A warning's type from HR's list (evaluation design §11.7). Null = not
 * classified yet: the warnings that predate the list, and free text until the
 * dashboard's form has it (plan F1). `type` stays, as the words it was issued
 * with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_warnings', function (Blueprint $table) {
            $table->foreignId('warning_type_id')->nullable()->after('type')->constrained('warning_types')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_warnings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warning_type_id');
        });
    }
};
