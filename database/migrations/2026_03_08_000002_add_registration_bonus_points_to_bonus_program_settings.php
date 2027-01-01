<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_program_settings', function (Blueprint $table) {
            $table->unsignedInteger('registration_bonus_points')
                ->default(0)
                ->after('points_lifetime_days');
        });
    }

    public function down(): void
    {
        Schema::table('bonus_program_settings', function (Blueprint $table) {
            $table->dropColumn('registration_bonus_points');
        });
    }
};
