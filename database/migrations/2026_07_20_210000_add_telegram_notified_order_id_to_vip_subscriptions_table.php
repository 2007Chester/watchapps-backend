<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_subscriptions', function (Blueprint $table) {
            $table->string('telegram_notified_order_id')->nullable()->after('last_charge_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('vip_subscriptions', function (Blueprint $table) {
            $table->dropColumn('telegram_notified_order_id');
        });
    }
};
