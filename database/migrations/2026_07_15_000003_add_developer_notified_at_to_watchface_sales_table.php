<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->timestamp('developer_notified_at')->nullable()->after('restored_at');
        });

        DB::table('watchface_sales')
            ->whereNotNull('confirmed_at')
            ->where('price', '>', 0)
            ->whereNull('developer_notified_at')
            ->update(['developer_notified_at' => DB::raw('COALESCE(confirmed_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropColumn('developer_notified_at');
        });
    }
};
