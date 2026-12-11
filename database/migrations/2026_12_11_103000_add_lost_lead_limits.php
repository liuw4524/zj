<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $rows = [];
        foreach ([
            'max_active_lost_leads' => '3',
            'max_daily_lost_leads' => '3',
        ] as $key => $value) {
            if (DB::table('settings')->where('key', $key)->exists()) {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('settings')->insert($rows);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', [
            'max_active_lost_leads',
            'max_daily_lost_leads',
        ])->delete();
    }
};
