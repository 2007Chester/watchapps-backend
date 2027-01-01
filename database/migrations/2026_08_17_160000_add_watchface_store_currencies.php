<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            if (! Schema::hasColumn('watchfaces', 'price_currency')) {
                $table->string('price_currency', 3)->default('RUB')->after('price');
            }
            if (! Schema::hasColumn('watchfaces', 'price_input')) {
                $table->decimal('price_input', 12, 2)->default(0)->after('price_currency');
            }
            if (! Schema::hasColumn('watchfaces', 'price_usd')) {
                $table->decimal('price_usd', 12, 2)->nullable()->after('price_input');
            }
            if (! Schema::hasColumn('watchfaces', 'price_eur')) {
                $table->decimal('price_eur', 12, 2)->nullable()->after('price_usd');
            }
        });

        $usd = (float) config('services.cbr.fallback_usd', 90);
        $eur = (float) config('services.cbr.fallback_eur', 98);

        DB::table('watchfaces')->orderBy('id')->chunkById(200, function ($rows) use ($usd, $eur) {
            foreach ($rows as $row) {
                $rub = (int) $row->price;
                DB::table('watchfaces')->where('id', $row->id)->update([
                    'price_currency' => 'RUB',
                    'price_input' => $rub,
                    'price_usd' => $usd > 0 ? round($rub / $usd, 2) : null,
                    'price_eur' => $eur > 0 ? round($rub / $eur, 2) : null,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            foreach (['price_eur', 'price_usd', 'price_input', 'price_currency'] as $column) {
                if (Schema::hasColumn('watchfaces', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
