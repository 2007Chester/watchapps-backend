<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->timestamp('restored_at')->nullable()->after('confirmed_at');
            $table->index('restored_at');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropIndex(['restored_at']);
            $table->dropColumn('restored_at');
        });
    }
};
