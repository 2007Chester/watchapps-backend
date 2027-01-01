<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            $table->dateTime('first_published_at')->nullable()->after('status');
        });

        // Backfill: считаем, что уже опубликованные/скрытые циферблаты публиковались ранее.
        DB::table('watchfaces')
            ->whereIn('status', ['published', 'hidden'])
            ->whereNull('first_published_at')
            ->update(['first_published_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            $table->dropColumn('first_published_at');
        });
    }
};
