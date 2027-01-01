<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            $table->boolean('discount_notify_groups')->default(true)->after('discount_notified_at');
            $table->boolean('discount_notify_subscribers')->default(true)->after('discount_notify_groups');
        });
    }

    public function down(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            $table->dropColumn([
                'discount_notify_groups',
                'discount_notify_subscribers',
            ]);
        });
    }
};
