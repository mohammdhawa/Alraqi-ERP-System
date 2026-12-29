<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * task_submissions.submitted_at — MariaDB gives a table's first NOT NULL
 * timestamp without a default ON UPDATE CURRENT_TIMESTAMP, so deciding on a
 * submission rewrote when it was handed in. A default of its own stops that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_submissions', function (Blueprint $table) {
            $table->timestamp('submitted_at')->useCurrent()->change();
        });
    }

    public function down(): void
    {
        // The default stays: taking it away would bring the rewriting back.
    }
};
