<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->unsignedInteger('bonus_spent_points')->nullable()->after('order_id');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropColumn('bonus_spent_points');
        });
    }
};
