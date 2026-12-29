<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The employee file (employee file design §9): who issued a paper, which newer
 * paper replaced it, why HR removed it, and which of its two expiry reminders
 * went. Rows already there are untouched, and all current.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->string('issuer')->nullable()->after('title');
            $table->foreignId('replaced_by_id')->nullable()->after('document_id')
                ->constrained('employee_documents')->nullOnDelete();
            $table->string('removal_reason', 1000)->nullable()->after('replaced_by_id');
            $table->timestamp('expiry_soon_notified_at')->nullable()->after('removal_reason');
            $table->timestamp('expiry_notified_at')->nullable()->after('expiry_soon_notified_at');

            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropIndex(['expires_at']);
            $table->dropConstrainedForeignId('replaced_by_id');
            $table->dropColumn(['issuer', 'removal_reason', 'expiry_soon_notified_at', 'expiry_notified_at']);
        });
    }
};
