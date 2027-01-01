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
            $table->unsignedTinyInteger('applications_min_discount_days')->nullable()->after('applications_min_discount_percent');
            $table->unsignedSmallInteger('applications_price_stable_hours')->nullable()->after('applications_min_discount_days');
        });

        Schema::table('watchface_price_baselines', function (Blueprint $table) {
            $table->timestamp('changed_at')->nullable()->after('recorded_on');
        });

        DB::table('banners')->where('slug', 'rasprodaza-1111')->update([
            'application_terms' => 'Скидку можно включить сейчас. В подборку принимается циферблат с действующей скидкой от 50%, которая длится не меньше 7 дней с сегодняшнего дня. Обычная цена не должна меняться в последние сутки до добавления циферблата в подборку.',
            'applications_min_discount_percent' => 50,
            'applications_min_discount_days' => 7,
            'applications_price_stable_hours' => 24,
            'applications_price_locked_since' => null,
        ]);
    }

    public function down(): void
    {
        Schema::table('watchface_price_baselines', function (Blueprint $table) {
            $table->dropColumn('changed_at');
        });

        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn([
                'applications_min_discount_days',
                'applications_price_stable_hours',
            ]);
        });
    }
};
