<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_category', function (Blueprint $table) {
            $table->unsignedInteger('position')
                ->default(0)
                ->after('category_id');
            $table->unique(['watchface_id', 'category_id'], 'watchface_category_unique');
        });

        DB::statement('UPDATE watchface_category SET position = id');
    }

    public function down(): void
    {
        Schema::table('watchface_category', function (Blueprint $table) {
            $table->dropUnique('watchface_category_unique');
            $table->dropColumn('position');
        });
    }
};
