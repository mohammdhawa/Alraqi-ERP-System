<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The values the owner decided (evaluation design §5, §6), in force from
 * 2000-01-01. A DATA MIGRATION: no cycle can start without them. The values
 * are written out, not read from the code, so a later change of the code's
 * defaults never changes what this migration does. Idempotent; down() leaves
 * the rows, since the tables' own migrations drop them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        if (! DB::table('performance_templates')->exists()) {
            $template = DB::table('performance_templates')->insertGetId([
                'name' => 'القالب العام', 'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('performance_template_versions')->insert([
                'template_id' => $template, 'effective_from' => '2000-01-01',
                'weight_1' => 15, 'weight_2' => 10, 'weight_3' => 30, 'weight_4' => 15,
                'weight_5' => 10, 'weight_6' => 5, 'weight_7' => 5, 'weight_8' => 10,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        if (! DB::table('performance_rule_versions')->exists()) {
            DB::table('performance_rule_versions')->insert([
                'effective_from' => '2000-01-01',
                'rules'          => json_encode([
                    'absences'            => [5 => 0, 4 => 1, 3 => 2, 2 => 4],
                    'lateness'            => [5 => 2, 4 => 5, 3 => 9, 2 => 15],
                    'tasks'               => [5 => 95, 4 => 85, 3 => 70, 2 => 50],
                    'min_day_share'       => 60,
                    'min_weight_share'    => 60,
                    'entry_days'          => 10,
                    'review_days'         => 5,
                    'review_request_days' => 7,
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        //
    }
};
