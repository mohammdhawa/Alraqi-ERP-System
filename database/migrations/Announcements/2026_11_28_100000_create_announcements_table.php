<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An announcement (documents design §12, D26): a title, a text and files
 * sent once to a fixed audience. Never edited; the sender or the system
 * administrator soft-deletes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->string('title', 150);
            $table->text('body');
            // AnnouncementAudience: All = 1, Managers = 2, Unit = 3.
            $table->unsignedTinyInteger('audience');
            $table->foreignId('unit_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->unsignedInteger('recipients_count');
            $table->foreignId('deleted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['sender_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
