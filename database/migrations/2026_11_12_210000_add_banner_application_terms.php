<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->text('application_terms')->nullable()->after('applications_per_developer');
            $table->unsignedTinyInteger('applications_min_discount_percent')->nullable()->after('application_terms');
            $table->date('applications_price_locked_since')->nullable()->after('applications_min_discount_percent');
        });

        Schema::create('watchface_price_baselines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('watchface_id')->unique()->constrained('watchfaces')->cascadeOnDelete();
            $table->unsignedInteger('price');
            $table->date('recorded_on');
            $table->timestamps();
        });

        $recordedOn = '2026-11-12';
        $now = now();
        DB::table('watchfaces')
            ->select(['id', 'price'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($recordedOn, $now) {
                $insert = [];
                foreach ($rows as $row) {
                    $insert[] = [
                        'watchface_id' => $row->id,
                        'price' => (int) $row->price,
                        'recorded_on' => $recordedOn,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($insert !== []) {
                    DB::table('watchface_price_baselines')->insertOrIgnore($insert);
                }
            });

        DB::table('banners')->where('slug', 'rasprodaza-1111')->update([
            'accepts_applications' => true,
            'application_terms' => 'В распродажу «ЧЕРНАЯ ПЯТНИЦА» принимаются циферблаты с действующей скидкой от 50%. Обычная цена должна оставаться той же, что и 12 ноября 2026 года: с этого дня и до добавления циферблата в подборку менять её нельзя.',
            'applications_min_discount_percent' => 50,
            'applications_price_locked_since' => $recordedOn,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('watchface_price_baselines');

        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn([
                'application_terms',
                'applications_min_discount_percent',
                'applications_price_locked_since',
            ]);
        });
    }
};
