<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أنواع الإنذارات (evaluation design §11.7, P9): HR's list, each type tied to
 * the one criterion it is evidence for, so no fault counts twice. None is
 * seeded: the company's types are HR's to give.
 *
 * No unique index on the name: a deleted type frees it, and neither MySQL nor
 * SQLite indexes "unique among the live rows". The request checks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warning_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->unsignedTinyInteger('criterion');   // WarningCriterion
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warning_types');
    }
};
