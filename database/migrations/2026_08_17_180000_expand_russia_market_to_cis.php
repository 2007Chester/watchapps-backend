<?php

use App\Support\WatchfaceLocale;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $cis = WatchfaceLocale::CIS_COUNTRIES;

        $watchfaceIds = DB::table('watchface_countries')
            ->whereIn('country_code', $cis)
            ->pluck('watchface_id')
            ->unique();

        foreach ($watchfaceIds as $watchfaceId) {
            $existing = DB::table('watchface_countries')
                ->where('watchface_id', $watchfaceId)
                ->pluck('country_code')
                ->all();
            $missing = array_values(array_diff($cis, $existing));
            $rows = array_map(fn ($code) => [
                'watchface_id' => $watchfaceId,
                'country_code' => $code,
                'created_at' => $now,
                'updated_at' => $now,
            ], $missing);
            if ($rows !== []) {
                DB::table('watchface_countries')->insert($rows);
            }
        }
    }

    public function down(): void
    {
        DB::table('watchface_countries')
            ->whereIn('country_code', array_values(array_diff(WatchfaceLocale::CIS_COUNTRIES, ['RU'])))
            ->delete();
    }
};
