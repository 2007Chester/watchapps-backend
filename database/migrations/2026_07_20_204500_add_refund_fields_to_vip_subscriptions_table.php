<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_subscriptions', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable()->after('last_charge_order_id');
            $table->string('refund_reason', 500)->nullable()->after('refunded_at');
            $table->string('refunded_order_id', 128)->nullable()->after('refund_reason');
            $table->foreignId('refunded_by_user_id')->nullable()->after('refunded_order_id')
                ->constrained('users')->nullOnDelete();
            $table->string('refunded_by_ip', 64)->nullable()->after('refunded_by_user_id');
            $table->text('refunded_by_user_agent')->nullable()->after('refunded_by_ip');
        });
    }

    public function down(): void
    {
        Schema::table('vip_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refunded_by_user_id');
            $table->dropColumn([
                'refunded_at',
                'refund_reason',
                'refunded_order_id',
                'refunded_by_ip',
                'refunded_by_user_agent',
            ]);
        });
    }
};
