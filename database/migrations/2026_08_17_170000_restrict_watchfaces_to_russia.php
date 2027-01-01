<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('watchface_countries')->delete();

        $rows = [];
        DB::table('watchfaces')->orderBy('id')->chunkById(200, function ($watchfaces) use (&$rows, $now) {
            foreach ($watchfaces as $watchface) {
                $rows[] = [
                    'watchface_id' => $watchface->id,
                    'country_code' => 'RU',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        });

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('watchface_countries')->insert($chunk);
        }
    }

    public function down(): void
    {
        DB::table('watchface_countries')->delete();
    }
};
