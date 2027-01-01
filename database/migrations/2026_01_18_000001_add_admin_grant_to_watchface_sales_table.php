<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->boolean('is_admin_grant')->default(false)->after('refund_reason');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropColumn('is_admin_grant');
        });
    }
};
