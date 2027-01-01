<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->foreignId('refunded_by_user_id')
                ->nullable()
                ->after('refund_reason')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('refunded_by_ip', 45)->nullable()->after('refunded_by_user_id');
            $table->string('refunded_by_user_agent', 255)->nullable()->after('refunded_by_ip');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropForeign(['refunded_by_user_id']);
            $table->dropColumn([
                'refunded_by_user_id',
                'refunded_by_ip',
                'refunded_by_user_agent',
            ]);
        });
    }
};
