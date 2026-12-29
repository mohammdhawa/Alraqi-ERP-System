<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The rules a cycle was started with; null until then (evaluation design §6.2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_cycles', function (Blueprint $table) {
            $table->foreignId('rule_version_id')->nullable()->after('status')->constrained('performance_rule_versions');
        });
    }

    public function down(): void
    {
        Schema::table('performance_cycles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rule_version_id');
        });
    }
};
